// Claude connector (hub) against a REAL WordPress: local files → upload links → media library / publish_article.
// Usage: CONN=<connection key> IMG=<dir with test images> node hub-publish-test.mjs
import { spawn } from 'node:child_process';
import fs from 'node:fs';
const p = spawn('node', [new URL('../../claude-plugin/server/sitechat-hub.mjs', import.meta.url).pathname], { stdio: ['pipe', 'pipe', 'inherit'] });
let buf = '', w = {}; p.stdout.on('data', (d) => { buf += d; let i; while ((i = buf.indexOf('\n')) >= 0) { const m = JSON.parse(buf.slice(0, i)); buf = buf.slice(i + 1); w[m.id]?.(m); } });
let id = 0; const call = (method, params) => new Promise((r) => { const i = ++id; w[i] = r; p.stdin.write(JSON.stringify({ jsonrpc: '2.0', id: i, method, params }) + '\n'); });
const t = async (name, args) => (await call('tools/call', { name, arguments: args })).result;
const J = (r) => JSON.parse(r.content[r.content.length - 1].text);
let pass = 0, fail = 0; const check = (n, c, x = '') => { c ? pass++ : fail++; console.log((c ? '  ✓ ' : '  ✗ ') + n + (c ? '' : ' ' + String(typeof x === 'string' ? x : JSON.stringify(x)).slice(0, 600))); };
const IMG = process.env.IMG, run = Math.random().toString(36).slice(2, 8);
const mk = (src, dst) => { fs.writeFileSync(dst, Buffer.concat([fs.readFileSync(src), Buffer.from('run:' + run + dst)])); return dst; };
const a = mk(`${IMG}/generated-image.png`, `/tmp/hub-a-${run}.png`), b = mk(`${IMG}/generated-2.png`, `/tmp/hub-b-${run}.png`), c = mk(`${IMG}/big.png`, `/tmp/hub-c-${run}.png`);
await call('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 't', version: '1' } });
check('connect', !(await t('site_connect', { connection_key: process.env.CONN })).isError);
check('8 hub tools', (await call('tools/list')).result.tools.length === 8);
let r = await t('site_upload_file', { path: a, alt: 'AI art', filename: `ai-art-${run}` });
let d = J(r);
check('local file → upload link → media library (WebP)', !r.isError && d.results[0].media.mime === 'image/webp' && d.results[0].media.url.includes(`ai-art-${run}`), d);
r = await t('site_upload_file', { path: c });
d = J(r); check('large local file (17 MB) uploaded via link, resized', !r.isError && Math.max(d.results[0].media.width, d.results[0].media.height) === 2560, d);
r = await t('site_publish_article', { article: { title: `Hub article ${run}`, content: '<p>Intro.</p>\n[[image:one]]\n<p>Middle.</p>\n[[image:two]]', status: 'publish', seo: { title: 'Hub', description: 'Hub test' } },
  images: [{ path: a, featured: true, alt: 'Hero', placement: 'none' }, { path: b, key: 'one', alt: 'One' }, { path: a, key: 'two', alt: 'Two again' }] });
d = J(r);
check('one-step publish with local images', !r.isError && d.published && d.images.length === 3 && d.featured_image, d);
check('duplicate local file reused, not uploaded twice', d.images[2].media_id === d.images[0].media_id && d.images[2].reused_existing, d.images);
r = await t('site_publish_article', { article: { title: `Hub missing ${run}`, content: '<p>x</p>\n[[image:1]]', status: 'publish' }, images: [{ path: '/tmp/does-not-exist.png' }] });
d = J(r);
check('missing local image → stays draft, reason given', d.status === 'draft' && d.local_upload_errors?.[0]?.error.includes('not found') && d.warnings.join(' ').includes('Kept as draft'), d);
if (process.env.WPDIR) {
  const { execSync } = await import('node:child_process');
  const wpset = (php) => execSync(`cd ${process.env.WPDIR} && php -r '$_SERVER["HTTP_HOST"]="localhost:8080"; require "wp/wp-load.php"; ${php}'`).toString();
  wpset('$s = get_option("scmcp_settings"); $s["disabled_tools"] = ["media_upload_link"]; update_option("scmcp_settings", $s);');
  r = await t('site_upload_file', { path: b, alt: 'Fallback' });
  d = J(r);
  check('site without upload links → falls back to base64 with checksum', !r.isError && d.results[0].media.source === 'base64', d);
  wpset('$s = get_option("scmcp_settings"); $s["disabled_tools"] = []; update_option("scmcp_settings", $s);');
}
console.log(`\nRESULT: ${pass} passed, ${fail} failed`); for (const f of [a, b, c]) fs.unlinkSync(f); p.kill(); process.exit(0);
