<?php
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
update_option('scmcp_settings', scmcp_default_settings()); update_option('scmcp_db_version', SCMCP_VERSION);
do_action('plugins_loaded'); do_action('rest_api_init');
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . (is_string($i) ? $i : json_encode($i)) . "\n"; } }
function mcp($key, $method, $params = []) {
  $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key; unset($GLOBALS['scmcp_scope'], $GLOBALS['scmcp_client_id'], $GLOBALS['scmcp_refused']);
  $r = new WP_REST_Request('POST', '/mcp'); $r->body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ?: new stdClass()]);
  $res = scmcp_handle($r); return [$res->status, json_decode(json_encode($res->data), true)];
}
function names($key) { [$s, $d] = mcp($key, 'tools/list'); return array_column($d['result']['tools'] ?? [], 'name'); }
function call($key, $tool, $args = []) { [$s, $d] = mcp($key, 'tools/call', ['name' => $tool, 'arguments' => $args ?: new stdClass()]); return $d['result'] ?? ['status' => $s]; }
function settings($ch) { $s = scmcp_settings(); update_option('scmcp_settings', array_merge($s, $ch)); }
global $wpdb;

echo "Modules\n";
$full = scmcp_create_key('Full', 1);
$all = names($full);
check('modules assigned to every tool', !array_filter(scmcp_all_tools(), function ($t) { return !isset(scmcp_modules()[$t['module']]); }));
check('builder tools listed', in_array('builder_get', $all) && in_array('builder_add_section', $all));
settings(['disabled_modules' => ['builders', 'plugins']]);
$n = names($full);
check('switched-off modules are hidden', !in_array('builder_get', $n) && !in_array('plugins_list', $n) && in_array('posts_list', $n));
$r = call($full, 'plugins_list'); check('…and refused if called anyway', $r['isError'] && strpos($r['content'][0]['text'], 'module is turned off') !== false, $r);
settings(['disabled_modules' => []]);

echo "Access levels per connection\n";
$ro = scmcp_create_key('Reader', 1, ['level' => 'readonly']);
$n = names($ro);
check('read-only key sees only read tools', $n && !array_diff($n, array_keys(array_filter(scmcp_all_tools(), function ($t) { return $t['mode'] === 'read'; }))), array_diff($n, array_keys(array_filter(scmcp_all_tools(), function ($t) { return $t['mode'] === 'read'; }))));
$r = call($ro, 'maintenance_mode', ['on' => true, 'confirm' => true]); check('read-only key cannot change', $r['isError'] && strpos($r['content'][0]['text'], 'read-only access') !== false && !get_option('scmcp_maintenance'), $r);
$ed = scmcp_create_key('Writer', 1, ['level' => 'editor']);
$n = names($ed);
check('Content & design key: builders/content/seo yes', in_array('builder_update', $n) && in_array('post_create', $n) && in_array('seo_update', $n));
check('Content & design key: no plugins/users/settings/db', !array_intersect(['plugin_install', 'plugins_list', 'user_save', 'option_update', 'db_query', 'settings_update'], $n), array_intersect(['plugin_install', 'plugins_list', 'user_save', 'option_update', 'db_query', 'settings_update'], $n));
$cu = scmcp_create_key('SEO bot', 1, ['level' => 'custom', 'modules' => ['seo', 'system'], 'custom_readonly' => true]);
$n = names($cu);
check('custom: only chosen modules, read-only', $n && !array_diff($n, ['license_status', 'seo_status', 'seo_get', 'seo_audit', 'site_info', 'activity_log', 'sessions_list']), $n);

echo "Pause, IP allowlist, expiry\n";
$cid = $wpdb->get_var("SELECT client_id FROM wp_scmcp_clients WHERE name='Writer'");
scmcp_client_meta_save($cid, array_merge(scmcp_client_meta($cid), ['paused' => true]));
[$s, $d] = mcp($ed, 'ping'); check('paused connection refused', $s === 401);
$l = $wpdb->get_row("SELECT * FROM wp_scmcp_log WHERE status='auth_failed' ORDER BY id DESC");
check('refusal logged with reason', $l && strpos($l->message, 'paused') !== false, $l);
scmcp_client_meta_save($cid, array_merge(scmcp_client_meta($cid), ['paused' => false, 'ips' => '10.0.0.0/8, 192.168.1.*']));
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
[$s] = mcp($ed, 'ping'); check('IP not in allowlist refused', $s === 401);
$_SERVER['REMOTE_ADDR'] = '10.20.30.40'; [$s] = mcp($ed, 'ping'); check('IP in CIDR allowed', $s === 200);
$_SERVER['REMOTE_ADDR'] = '192.168.1.77'; [$s] = mcp($ed, 'ping'); check('IP wildcard allowed', $s === 200);
check('IPv6 CIDR', scmcp_ip_allowed('2001:db8::5', '2001:db8::/32') && !scmcp_ip_allowed('2001:db9::5', '2001:db8::/32'));
check('/28 boundary', scmcp_ip_allowed('203.0.113.14', '203.0.113.0/28') && !scmcp_ip_allowed('203.0.113.16', '203.0.113.0/28'));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$exp = scmcp_create_key('Temp', 1, [], 7);
$row = $wpdb->get_row("SELECT t.expires FROM wp_scmcp_tokens t JOIN wp_scmcp_clients c ON c.client_id=t.client_id WHERE c.name='Temp'");
check('expiring key gets an end date', abs($row->expires - (time() + 7 * 86400)) < 5);
$wpdb->query("UPDATE wp_scmcp_tokens SET expires=" . (time() - 1) . " WHERE client_id=(SELECT client_id FROM wp_scmcp_clients WHERE name='Temp')");
[$s] = mcp($exp, 'ping'); check('expired key refused', $s === 401);

echo "Rate limit & alerts\n";
settings(['rate_limit' => 3]);
$rl = scmcp_create_key('Busy', 1);
for ($i = 0; $i < 3; $i++) call($rl, 'activity_log');
$r = call($rl, 'activity_log'); check('4th action in a minute is rate limited', $r['isError'] && strpos($r['content'][0]['text'], 'Rate limit') !== false, $r);
settings(['rate_limit' => 0, 'notify_email' => 'owner@example.com', 'notify_destructive' => true]);
$GLOBALS['__mail'] = [];
call($full, 'maintenance_mode', ['on' => true, 'confirm' => true]);
check('destructive action emails the owner', count($GLOBALS['__mail']) === 1 && $GLOBALS['__mail'][0][0] === 'owner@example.com' && strpos($GLOBALS['__mail'][0][1], 'maintenance_mode') !== false, $GLOBALS['__mail']);
call($full, 'activity_log'); check('reads do not email', count($GLOBALS['__mail']) === 1);

echo "Activity log\n";
call($full, 'maintenance_mode', ['on' => false]);
$l = $wpdb->get_row("SELECT * FROM wp_scmcp_log WHERE tool='maintenance_mode' ORDER BY id DESC");
check('asking for confirmation is logged', $l->status === 'confirm' && $l->kind === 'danger', $l);
$l = $wpdb->get_row("SELECT * FROM wp_scmcp_log WHERE tool='maintenance_mode' AND ok=1 ORDER BY id DESC");
check('log row has connection id, name, type', $l->client_id !== '' && $l->client === 'Key: Full' && $l->kind === 'danger' && $l->status === 'ok', $l);
check('internal confirm flag not stored', strpos($l->args, '__confirmed') === false, $l->args);
$l = $wpdb->get_row("SELECT * FROM wp_scmcp_log WHERE status='blocked' ORDER BY id DESC"); check('blocked attempts logged', (bool)$l);

$r = json_decode(call($full, 'sessions_list')['content'][0]['text'], true);
$me = array_values(array_filter($r['connections'], function ($c) { return $c['this_connection']; }));
check('AI can list sessions (and knows which is itself)', count($r['connections']) >= 4 && $me && $me[0]['name'] === 'Full' && !isset($me[0]['key']), $r);
$r = json_decode(call($full, 'activity_log', ['changes_only' => true])['content'][0]['text'], true);
check('AI activity log: changes only', $r && !array_filter($r, function ($x) { return !in_array($x['type'], ['write', 'danger']) || $x['result'] !== 'ok'; }), $r);
$L = scmcp_license_links();
check('default links: Shop, My Account, License keys on odealing.com', $L['shop'] === 'https://odealing.com/shop/' && $L['account'] === 'https://odealing.com/my-account/' && $L['api_keys'] === 'https://odealing.com/my-account/api-keys/', $L);
echo "Admin screens\n";
require __DIR__ . '/../wordpress-plugin/admin/settings.php';
foreach (['wp_nonce_field' => '', 'submit_button' => '', 'esc_textarea' => 'x', 'number_format_i18n' => '1', 'checked' => '', 'selected' => '', 'add_options_page' => '', 'is_ssl' => true, 'get_edit_user_link' => ''] as $fn => $ret) if (!function_exists($fn)) eval("function $fn(...\$a) { return " . var_export($ret, true) . "; }");
[$f1, $p1] = scmcp_log_filters(['kind' => 'changes', 'q' => 'abc', 'from' => '2026-01-01']);
check('activity filter SQL builds', strpos($f1, "kind IN ('write','danger')") !== false && count($p1) === 4, [$f1, $p1]);
$sess = scmcp_sessions();
$names = array_column($sess, 'name');
check('sessions list connections with usage', in_array('Full', $names) && in_array('Writer', $names) && !in_array('Temp', $names), $names);
$fullS = array_values(array_filter($sess, function ($s) { return $s->name === 'Full'; }))[0];
check('session stats (calls, changes, active, IP)', $fullS->calls >= 4 && $fullS->changes >= 1 && $fullS->active && $fullS->ip === '127.0.0.1', $fullS);
check('ended sessions shown on request', in_array('Temp', array_column(scmcp_sessions(true), 'name')));
foreach (['keys', 'sessions', 'activity', 'controls', 'settings', 'connect', 'secret'] as $tab) {
  $_GET = ['tab' => $tab]; ob_start(); $err = null;
  set_error_handler(function ($no, $str, $file, $line) use (&$err) { $err = "$str @ " . basename($file) . ":$line"; return true; });
  try { scmcp_settings_page(); } catch (Throwable $e) { $err = $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(); }
  restore_error_handler(); $html = ob_get_clean();
  check("admin tab '$tab' renders cleanly", !$err && strlen($html) > 500, $err);
}
$_GET = ['tab' => 'activity', 'client' => $fullS->client_id]; ob_start(); scmcp_settings_page(); $h = ob_get_clean();
check('activity filtered by connection', strpos($h, 'maintenance_mode') !== false && strpos($h, '>Key: Reader</a>') === false);

echo "\nRESULT: $pass passed, $fail failed\n";
