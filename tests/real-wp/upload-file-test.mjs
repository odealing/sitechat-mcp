import { spawn } from 'node:child_process';
// Usage: CONN=<connection key> PID=<post id> node upload-file-test.mjs   (needs /tmp/team-photo.jpg)
const PID = Number(process.env.PID);
const p = spawn('node', ['' + new URL('../../claude-plugin/server/sitechat-hub.mjs', import.meta.url).pathname + ''], { stdio: ['pipe', 'pipe', 'inherit'] });
let buf = '', w = {}; p.stdout.on('data', d => { buf += d; let i; while ((i = buf.indexOf('\n')) >= 0) { const m = JSON.parse(buf.slice(0, i)); buf = buf.slice(i + 1); w[m.id]?.(m); } });
let id = 0; const call = (method, params) => new Promise(r => { const i = ++id; w[i] = r; p.stdin.write(JSON.stringify({ jsonrpc: '2.0', id: i, method, params }) + '\n'); });
const t = async (name, args) => (await call('tools/call', { name, arguments: args })).result;
let pass = 0, fail = 0; const check = (n, c, x = '') => { c ? pass++ : fail++; console.log((c ? '  ✓ ' : '  ✗ ') + n + (c ? '' : ' ' + x)); };
await call('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 't', version: '1' } });
check('connect real site', !(await t('site_connect', { connection_key: process.env.CONN })).isError);
let r = await t('site_upload_file', { path: '/tmp/team-photo.jpg', alt: 'Our team', post_id: PID, set_featured: true });
let d = JSON.parse(r.content[0].text);
check('local file uploaded to media library', !r.isError && d.uploaded === 1 && d.results[0].media.url.includes('/wp-content/uploads/'), r.content[0].text);
check('attached + alt', d.results[0].media.attached_to === PID && d.results[0].media.alt === 'Our team', r.content[0].text);
r = await t('site_run', { tool: 'post_get', arguments: { id: PID } });
check('became featured image', JSON.parse(r.content[1].text).featured_image?.id === d.results[0].media.id);
r = await t('site_upload_file', { paths: ['/tmp/nope.jpg'] }); check('missing file explained', r.isError && r.content[0].text.includes('not found'));
console.log('RESULT: ' + pass + ' passed, ' + fail + ' failed'); p.kill(); process.exit(0);
