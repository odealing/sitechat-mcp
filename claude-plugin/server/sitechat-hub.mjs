#!/usr/bin/env node
// SiteChat Hub — one MCP server that manages many WordPress sites.
// Each site runs the "SiteChat MCP" WordPress plugin and gives you a connection key
// (Settings → SiteChat MCP → Connection keys). Paste keys here via the site_connect tool.
// No dependencies: Node 18+ only. Talks MCP over stdio (newline-delimited JSON-RPC).

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';

const VERSION = '1.3.0';
const CONFIG = process.env.SITECHAT_CONFIG || path.join(os.homedir(), '.sitechat', 'sites.json');
const TIMEOUT_MS = Number(process.env.SITECHAT_TIMEOUT_MS || 180000);

// ---------- storage ----------
function load() {
  try { const d = JSON.parse(fs.readFileSync(CONFIG, 'utf8')); return Array.isArray(d.sites) ? d : { sites: [] }; }
  catch { return { sites: [] }; }
}
function save(d) {
  fs.mkdirSync(path.dirname(CONFIG), { recursive: true, mode: 0o700 });
  const tmp = CONFIG + '.tmp';
  fs.writeFileSync(tmp, JSON.stringify(d, null, 2), { mode: 0o600 });
  fs.renameSync(tmp, CONFIG);
  try { fs.chmodSync(CONFIG, 0o600); } catch {}
}
const slugify = (s) => String(s || '').toLowerCase().replace(/^https?:\/\//, '').replace(/^www\./, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

function findSite(ref) {
  const { sites } = load();
  if (!sites.length) throw new Error('No sites connected yet. Ask the user for a connection key (WordPress → Settings → SiteChat MCP → Connection keys → Create key) and call site_connect.');
  if (!ref) { if (sites.length === 1) return sites[0]; throw new Error('Several sites are connected; say which one. Connected: ' + sites.map((s) => s.id).join(', ')); }
  const r = slugify(ref);
  const hit = sites.find((s) => s.id === r) || sites.find((s) => slugify(s.name) === r) || sites.find((s) => slugify(s.site).startsWith(r))
    || sites.filter((s) => s.id.includes(r) || slugify(s.name).includes(r) || slugify(s.site).includes(r));
  if (Array.isArray(hit)) {
    if (hit.length === 1) return hit[0];
    throw new Error(`"${ref}" ${hit.length ? 'matches several sites: ' + hit.map((s) => s.id).join(', ') : 'is not a connected site. Connected: ' + sites.map((s) => s.id).join(', ')}`);
  }
  return hit;
}

function decodeKey(input) {
  const s = String(input || '').trim();
  const m = s.match(/sitechat_([A-Za-z0-9_-]+)/);
  if (!m) throw new Error('That is not a SiteChat connection key. It should start with "sitechat_". Create one in WordPress → Settings → SiteChat MCP → Connection keys.');
  let b64 = m[1].replace(/-/g, '+').replace(/_/g, '/');
  while (b64.length % 4) b64 += '=';
  let d;
  try { d = JSON.parse(Buffer.from(b64, 'base64').toString('utf8')); } catch { throw new Error('The connection key looks damaged (copy it again, all of it).'); }
  if (!d.url || !d.key || !/^https?:\/\//.test(d.url)) throw new Error('The connection key is incomplete (copy it again, all of it).');
  if (d.url.startsWith('http://') && !/^http:\/\/(localhost|127\.0\.0\.1)/.test(d.url)) throw new Error('This site is not using HTTPS. Install an SSL certificate first so the key is not sent in the clear.');
  return d;
}

// ---------- talking to a WordPress site ----------
let rpcId = 1;
async function remote(site, method, params = {}) {
  let res, text;
  try {
    res = await fetch(site.url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: 'Bearer ' + site.key, 'MCP-Protocol-Version': '2025-06-18', 'User-Agent': 'SiteChat-Hub/' + VERSION },
      body: JSON.stringify({ jsonrpc: '2.0', id: rpcId++, method, params }),
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    text = await res.text();
  } catch (e) {
    throw new Error(`Could not reach ${site.site} (${e.name === 'TimeoutError' ? 'timed out' : e.message}). Check the site is online.`);
  }
  if (res.status === 401 || res.status === 404) throw new Error(`${site.name}: the connection key was rejected (revoked, or the admin who created it lost admin rights). Create a new key and run site_connect again.`);
  if (res.status === 503) throw new Error(`${site.name}: SiteChat MCP is switched off in WordPress (Settings → SiteChat MCP).`);
  let body;
  try {
    if (text.startsWith('event:') || text.startsWith('data:')) text = text.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5)).pop() || '';
    body = JSON.parse(text);
  } catch {
    throw new Error(`${site.name} answered with HTTP ${res.status} but not JSON — a firewall, security plugin or cache is probably blocking /wp-json/sitechat/v1/. First bytes: ${text.slice(0, 200)}`);
  }
  if (body.error) throw new Error(`${site.name}: ${body.error.message || JSON.stringify(body.error)}`);
  return body.result;
}

const toolCache = new Map(); // site id -> {at, tools}
async function siteTools(site, fresh = false) {
  const c = toolCache.get(site.id);
  if (!fresh && c && Date.now() - c.at < 10 * 60 * 1000) return c.tools;
  const r = await remote(site, 'tools/list');
  toolCache.set(site.id, { at: Date.now(), tools: r.tools || [] });
  return r.tools || [];
}


// ---------- local files → site ----------
const MIME = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp', avif: 'image/avif', pdf: 'application/pdf', mp4: 'video/mp4', mp3: 'audio/mpeg', svg: 'image/svg+xml' };
function readLocal(raw) {
  const file = path.resolve(String(raw).replace(/^~(?=$|\/|\\)/, os.homedir()));
  let st;
  try { st = fs.statSync(file); } catch { throw new Error(`file not found on this computer: ${file}`); }
  if (!st.isFile()) throw new Error(`not a file: ${file}`);
  const max = Number(process.env.SITECHAT_MAX_UPLOAD_MB || 100) * 1048576;
  if (st.size > max) throw new Error(`file is ${(st.size / 1048576).toFixed(1)} MB; this computer's limit is ${max / 1048576} MB (SITECHAT_MAX_UPLOAD_MB)`);
  const buf = fs.readFileSync(file);
  const ext = path.extname(file).slice(1).toLowerCase();
  return { file, buf, name: path.basename(file), mime: MIME[ext] || 'application/octet-stream', sha256: crypto.createHash('sha256').update(buf).digest('hex') };
}
async function toolJson(site, name, args) {
  const r = await remote(site, 'tools/call', { name, arguments: args });
  const text = (r.content || []).map((c) => c.text || '').join('\n');
  let d; try { d = JSON.parse(text); } catch { d = { error: text }; }
  if (r.isError) { const e = new Error(d.error ? d.error + (d.hint ? ' (' + d.hint + ')' : '') : text); e.code = d.code; throw e; }
  return d;
}
/** Upload a local file: one-time upload link + PUT (preferred), base64 fallback for older sites. meta=null → only upload, return {upload_id}. */
async function uploadLocal(site, raw, meta) {
  const f = readLocal(raw);
  let link;
  try { link = await toolJson(site, 'media_upload_link', { filename: f.name, mime_type: f.mime, size: f.buf.length, sha256: f.sha256 }); }
  catch (e) {
    if (!/Unknown tool|not found|turned off|not allowed to use/i.test(e.message)) throw e;
    if (meta === null) throw new Error('this site\'s SiteChat plugin is too old for upload links; update it to 1.3+');
    if (f.buf.length > 6 * 1048576) throw new Error('this site\'s SiteChat plugin is older than 1.3 and only accepts small files; update the WordPress plugin');
    return toolJson(site, 'media_upload', { ...meta, base64: f.buf.toString('base64'), filename: meta.filename || f.name, sha256: f.sha256 });
  }
  let res, body;
  try {
    res = await fetch(link.upload_url, { method: 'PUT', headers: { 'Content-Type': f.mime, 'User-Agent': 'SiteChat-Hub/' + VERSION }, body: f.buf, signal: AbortSignal.timeout(TIMEOUT_MS) });
    body = await res.text();
  } catch (e) { throw new Error(`upload to ${site.name} failed: ${e.message}`); }
  let j; try { j = JSON.parse(body); } catch { throw new Error(`upload to ${site.name} failed (HTTP ${res.status}); a firewall or upload limit may be blocking PUT requests to /wp-json/sitechat/v1/upload/. First bytes: ${body.slice(0, 150)}`); }
  if (!res.ok || !j.ok) throw new Error(`upload refused (HTTP ${res.status}): ${j.error || body.slice(0, 200)}`);
  if (meta === null) return { upload_id: link.upload_id, bytes: j.bytes };
  return toolJson(site, 'media_upload', { ...meta, upload_id: link.upload_id, filename: meta.filename || f.name.replace(/\.[^.]+$/, '') });
}

// ---------- hub tools ----------
const SITE = { type: 'string', description: 'Which site: its id, name or domain (from sites_list). Optional when only one site is connected.' };
const TOOLS = [
  {
    name: 'sites_list', title: 'List connected WordPress sites',
    description: 'Lists the WordPress sites connected to SiteChat. Set check=true to test each connection and count its tools.',
    inputSchema: { type: 'object', properties: { check: { type: 'boolean', description: 'Test every connection now' } } },
    annotations: { readOnlyHint: true },
  },
  {
    name: 'site_connect', title: 'Connect a WordPress site',
    description: 'Connects a WordPress site using the connection key the user copied from WordPress → Settings → SiteChat MCP → Connection keys (starts with "sitechat_"). Tests the key before saving. Reconnecting the same site replaces its old key.',
    inputSchema: { type: 'object', properties: { connection_key: { type: 'string', description: 'The full key starting with sitechat_' }, nickname: { type: 'string', description: 'Optional short name, e.g. "news"' } }, required: ['connection_key'] },
    annotations: { readOnlyHint: false, destructiveHint: false },
  },
  {
    name: 'site_disconnect', title: 'Disconnect a site',
    description: 'Removes a site from SiteChat on this computer. (To fully revoke access, also revoke the key in WordPress.)',
    inputSchema: { type: 'object', properties: { site: SITE }, required: ['site'] },
    annotations: { readOnlyHint: false, destructiveHint: true },
  },
  {
    name: 'site_tools', title: 'See what you can do on a site',
    description: 'Lists the tools available on a site (posts, pages, media, SEO, plugins, themes, cache, users, settings, WooCommerce…). Pass tool=NAME to get that tool\'s full argument schema before calling it.',
    inputSchema: { type: 'object', properties: { site: SITE, tool: { type: 'string', description: 'Optional: one tool name for its full schema' } } },
    annotations: { readOnlyHint: true },
  },
  {
    name: 'site_run', title: 'Run a tool on a site',
    description: 'Runs one WordPress tool on one site, e.g. tool="posts_list", arguments={"post_type":"page"}. Use site_tools first to find tool names and arguments. Destructive tools need arguments.confirm=true, which you may only send after the user explicitly agreed.',
    inputSchema: { type: 'object', properties: { site: SITE, tool: { type: 'string' }, arguments: { type: 'object', additionalProperties: true, description: 'Arguments for the tool' } }, required: ['tool'] },
    annotations: { readOnlyHint: false, destructiveHint: true, openWorldHint: true },
  },
  {
    name: 'site_upload_file', title: 'Upload files from this computer',
    description: 'Uploads image (or document) files from this computer into a site\'s media library. Files go straight to the site over a one-time upload link (no size games through the chat); JPEG/PNG are converted to WebP when smaller. Optional: filename (SEO name), alt, title, caption, description, attach to post_id, set_featured (first file), insert into the post (insert: {position: end|start|after_paragraph:N|after_heading:N|placeholder, placeholder: "[[image:x]]"}). Returns media ids and URLs.',
    inputSchema: { type: 'object', properties: { site: SITE, path: { type: 'string', description: 'File path, e.g. ~/Pictures/team.jpg' }, paths: { type: 'array', items: { type: 'string' }, description: 'Several files' },
      filename: { type: 'string' }, alt: { type: 'string' }, title: { type: 'string' }, caption: { type: 'string' }, description: { type: 'string' }, post_id: { type: 'integer' }, set_featured: { type: 'boolean' },
      insert: { type: 'object', additionalProperties: true }, optimize: { type: 'boolean' } } },
    annotations: { readOnlyHint: false, destructiveHint: false, openWorldHint: true },
  },
  {
    name: 'site_publish_article', title: 'Publish an article with images from this computer',
    description: 'One step: uploads local image files to the site and calls publish_article with them. Give the article fields (title, content, status, categories, tags, excerpt, seo, type, id to update…) in "article", and the images in "images": each {path, key, alt, caption, title, filename, featured, placement}. Put [[image:KEY]] on its own line in the content where each image goes. If an image fails the post stays a draft and the reason is reported.',
    inputSchema: { type: 'object', properties: { site: SITE, article: { type: 'object', additionalProperties: true, description: 'publish_article arguments (title and content required)' },
      images: { type: 'array', items: { type: 'object', properties: { path: { type: 'string' }, url: { type: 'string' }, media_id: { type: 'integer' }, key: { type: 'string' }, alt: { type: 'string' }, caption: { type: 'string' }, title: { type: 'string' }, filename: { type: 'string' }, featured: { type: 'boolean' }, placement: { type: 'string' } }, additionalProperties: true } } }, required: ['article'] },
    annotations: { readOnlyHint: false, destructiveHint: false, openWorldHint: true },
  },
  {
    name: 'sites_run_all', title: 'Run a tool on many sites at once',
    description: 'Runs the same tool on several (default: all) connected sites in parallel and returns each result — e.g. check plugin updates, purge cache, site health or SEO audit on every site. Destructive tools still need arguments.confirm=true after the user agreed.',
    inputSchema: { type: 'object', properties: { tool: { type: 'string' }, arguments: { type: 'object', additionalProperties: true }, sites: { type: 'array', items: { type: 'string' }, description: 'Optional list of site ids/names; default all' } }, required: ['tool'] },
    annotations: { readOnlyHint: false, destructiveHint: true, openWorldHint: true },
  },
];

const ok = (data) => ({ content: [{ type: 'text', text: typeof data === 'string' ? data : JSON.stringify(data, null, 2) }], isError: false });
const fail = (msg) => ({ content: [{ type: 'text', text: msg }], isError: true });
const publicSite = (s) => ({ id: s.id, name: s.name, site: s.site, connected: s.added });

async function runTool(name, a = {}) {
  switch (name) {
    case 'sites_list': {
      const { sites } = load();
      if (!sites.length) return ok({ sites: [], next: 'No sites yet. Ask the user to create a connection key in WordPress (Settings → SiteChat MCP → Connection keys) and paste it here, then call site_connect.' });
      if (!a.check) return ok({ sites: sites.map(publicSite) });
      const rows = await Promise.all(sites.map(async (s) => { try { return { ...publicSite(s), status: 'ok', tools: (await siteTools(s, true)).length }; } catch (e) { return { ...publicSite(s), status: 'error', error: e.message }; } }));
      return ok({ sites: rows });
    }
    case 'site_connect': {
      const d = decodeKey(a.connection_key);
      const id = slugify(a.nickname) || slugify(new URL(d.site || d.url).host);
      const site = { id, name: d.name || id, site: d.site || new URL(d.url).origin + '/', url: d.url, key: d.key, added: new Date().toISOString() };
      const init = await remote(site, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'sitechat-hub', version: VERSION } });
      const tools = await siteTools(site, true);
      const data = load();
      data.sites = data.sites.filter((s) => s.id !== id && s.url !== site.url);
      data.sites.push(site);
      save(data);
      return ok({ connected: publicSite(site), tools: tools.length, server: init.serverInfo, sites_now: data.sites.map((s) => s.id) });
    }
    case 'site_disconnect': {
      const s = findSite(a.site);
      const data = load(); data.sites = data.sites.filter((x) => x.id !== s.id); save(data); toolCache.delete(s.id);
      return ok({ removed: s.id, note: 'Also revoke the key in WordPress → Settings → SiteChat MCP → Connection keys if it should never work again.' });
    }
    case 'site_tools': {
      const s = findSite(a.site);
      const tools = await siteTools(s, !!a.tool);
      if (a.tool) {
        const t = tools.find((x) => x.name === a.tool);
        if (!t) return fail(`No tool "${a.tool}" on ${s.name}. It may be switched off in that site's SiteChat settings or need a plugin that isn't active.`);
        return ok({ site: s.id, ...t });
      }
      return ok({ site: s.id, name: s.name, tools: tools.map((t) => ({ name: t.name, about: (t.description || '').slice(0, 150), args: Object.keys(t.inputSchema?.properties || {}).map((k) => (t.inputSchema.required || []).includes(k) ? k + '*' : k).join(', '), ...(t.annotations?.readOnlyHint ? { readOnly: true } : {}), ...(t.annotations?.destructiveHint ? { destructive: true } : {}) })), note: '* = required. Destructive tools need confirm=true after the user agrees.' });
    }
    case 'site_run': {
      const s = findSite(a.site);
      if (!a.tool) return fail('Say which tool to run (see site_tools).');
      const r = await remote(s, 'tools/call', { name: a.tool, arguments: a.arguments || {} });
      const content = Array.isArray(r.content) ? r.content : [{ type: 'text', text: JSON.stringify(r) }];
      return { content: [{ type: 'text', text: `[${s.name} · ${a.tool}]` }, ...content], isError: !!r.isError };
    }
    case 'site_upload_file': {
      const s = findSite(a.site);
      const list = [...(a.paths || []), ...(a.path ? [a.path] : [])];
      if (!list.length) return fail('Give "path" (or "paths") of the file(s) to upload.');
      const results = [];
      for (const [i, raw] of list.entries()) {
        try {
          const meta = {};
          for (const k of ['alt', 'title', 'caption', 'description', 'post_id', 'optimize']) if (a[k] !== undefined) meta[k] = a[k];
          if (a.filename) meta.filename = list.length > 1 ? `${a.filename}-${i + 1}` : a.filename;
          if (a.post_id && a.set_featured && i === 0) meta.set_featured = true;
          if (a.post_id && a.insert) meta.insert = a.insert;
          const media = await uploadLocal(s, raw, meta);
          results.push({ file: raw, ok: true, media });
        } catch (e) { results.push({ file: raw, ok: false, error: e.message }); }
      }
      return { content: [{ type: 'text', text: JSON.stringify({ site: s.id, uploaded: results.filter((x) => x.ok).length, results }, null, 2) }], isError: results.every((x) => !x.ok) };
    }
    case 'site_publish_article': {
      const s = findSite(a.site);
      const art = { ...(a.article || {}) };
      if (!art.title || !art.content) return fail('article.title and article.content are required.');
      const images = [];
      const uploadErrors = [];
      for (const [i, img] of (a.images || []).entries()) {
        const { path: p, ...rest } = img;
        if (p) {
          try { const up = await uploadLocal(s, p, null); images.push({ ...rest, upload_id: up.upload_id }); }
          catch (e) { uploadErrors.push({ image: img.key || String(i + 1), file: p, error: e.message }); }
        } else images.push(rest);
      }
      if (images.length) art.images = [...(art.images || []), ...images];
      const requested = art.status || 'draft';
      if (uploadErrors.length && art.on_image_error !== 'skip' && requested !== 'draft') art.status = 'draft'; // never publish with missing images unless asked
      const r = await remote(s, 'tools/call', { name: 'publish_article', arguments: art });
      const text = (r.content || []).map((c) => c.text || '').join('\n');
      let parsed; try { parsed = JSON.parse(text); } catch { parsed = text; }
      if (uploadErrors.length && parsed && typeof parsed === 'object') {
        parsed.local_upload_errors = uploadErrors;
        if (art.status !== requested) (parsed.warnings ||= []).push(`Kept as draft (requested: ${requested}) because ${uploadErrors.length} local image(s) could not be uploaded. Fix them or pass on_image_error: "skip".`);
      }
      return { content: [{ type: 'text', text: JSON.stringify(parsed, null, 2) }], isError: !!r.isError };
    }
    case 'sites_run_all': {
      const { sites } = load();
      const chosen = a.sites?.length ? a.sites.map(findSite) : sites;
      if (!chosen.length) return fail('No sites connected yet.');
      const results = await Promise.all(chosen.map(async (s) => {
        try {
          const r = await remote(s, 'tools/call', { name: a.tool, arguments: a.arguments || {} });
          const text = (r.content || []).map((c) => c.text || '').join('\n');
          let parsed; try { parsed = JSON.parse(text); } catch { parsed = text.length > 20000 ? text.slice(0, 20000) + '… (truncated)' : text; }
          return { site: s.id, ok: !r.isError, result: parsed };
        } catch (e) { return { site: s.id, ok: false, error: e.message }; }
      }));
      return ok({ tool: a.tool, results });
    }
    default:
      return fail('Unknown tool: ' + name);
  }
}

// ---------- MCP over stdio ----------
const INSTRUCTIONS = `SiteChat Hub manages one or more WordPress sites.
- Call sites_list first. If no sites are connected, ask the user for a connection key (WordPress admin → Settings → SiteChat MCP → Connection keys → Create key → "Copy connection key") and call site_connect.
- To work on a site: site_tools (find the tool and its arguments) → site_run. For the same job on several sites use sites_run_all.\n- Images: files on this computer → site_upload_file (or site_publish_article to publish an article with local images in one step). Public image URLs → site_run media_upload, or put <img> tags in post content (post_create/post_update import them into the media library automatically). Never invent image URLs.
- Never send confirm=true until the user has clearly agreed to that exact destructive action (deleting, updates, installs, settings, bulk replace, user changes).
- If a site reports a license problem (error code starting with license_), show the user that message exactly, including its links (https://odealing.com/shop, https://odealing.com/my-account/, https://odealing.com/my-account/api-keys/), and stop working on that site.
- Never print connection keys back to the user.`;

function send(msg) { process.stdout.write(JSON.stringify(msg) + '\n'); }

async function handle(m) {
  const { id, method, params } = m;
  const has = Object.prototype.hasOwnProperty.call(m, 'id');
  try {
    let result;
    switch (method) {
      case 'initialize':
        result = { protocolVersion: ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'].includes(params?.protocolVersion) ? params.protocolVersion : '2025-06-18', capabilities: { tools: { listChanged: false } }, serverInfo: { name: 'sitechat-hub', title: 'SiteChat — WordPress sites', version: VERSION }, instructions: INSTRUCTIONS };
        break;
      case 'ping': result = {}; break;
      case 'tools/list': result = { tools: TOOLS }; break;
      case 'tools/call':
        try { result = await runTool(params?.name, params?.arguments || {}); }
        catch (e) { result = fail(e.message); }
        break;
      case 'resources/list': result = { resources: [] }; break;
      case 'prompts/list': result = { prompts: [] }; break;
      default:
        if (!has || method?.startsWith('notifications/')) return;
        return send({ jsonrpc: '2.0', id, error: { code: -32601, message: 'Method not found: ' + method } });
    }
    if (has) send({ jsonrpc: '2.0', id, result });
  } catch (e) {
    if (has) send({ jsonrpc: '2.0', id, error: { code: -32603, message: e.message } });
  }
}

let buf = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => {
  buf += chunk;
  let i;
  while ((i = buf.indexOf('\n')) >= 0) {
    const line = buf.slice(0, i).trim(); buf = buf.slice(i + 1);
    if (!line) continue;
    let msg; try { msg = JSON.parse(line); } catch { send({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } }); continue; }
    for (const m of Array.isArray(msg) ? msg : [msg]) handle(m);
  }
});
process.stdin.on('end', () => process.exit(0));
