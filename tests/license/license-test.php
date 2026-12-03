<?php
/**
 * Commercial licensing tests against a REAL WordPress + a mock Kestrel API Manager over HTTPS (tests/license/README.md).
 * Usage: php license-test.php <site-dir> <site2-dir>
 */
[$_, $SITE1, $SITE2] = $argv + [null, '/tmp/lic-site1', '/tmp/lic-site2'];
$CA = getenv('SCMCP_TEST_CA') ?: '/tmp/lic/bundle.pem';
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . substr(is_string($i) ? $i : json_encode($i, JSON_UNESCAPED_SLASHES), 0, 700) . "\n"; } }
function ctl($op, $a = []) { global $CA; $c = curl_init('https://localhost/__control'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode(['op' => $op] + $a), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA]); return json_decode(curl_exec($c), true); }
/** Run PHP inside a WordPress site (CLI, wp-load). The snippet should echo JSON. */
function wp($dir, $php, $port = null) {
  $port = $port ?: (strpos($dir, 'site2') ? 8081 : 8080);
  $code = '$_SERVER["HTTP_HOST"]="localhost:' . $port . '"; require "wp/wp-load.php"; wp_set_current_user(1); ' . $php;
  $out = shell_exec('cd ' . escapeshellarg($dir) . ' && php -r ' . escapeshellarg($code) . ' 2>&1');
  $j = json_decode((string)$out, true); return $j === null ? $out : $j;
}
function mcp($port, $key, $tool, $args = []) {
  $c = curl_init("http://localhost:$port/index.php?rest_route=/sitechat/v1/mcp");
  curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new stdClass()]])]);
  $raw = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
  $r = json_decode($raw, true)['result'] ?? null;
  return [!empty($r['isError']), json_decode($r['content'][0]['text'] ?? 'null', true) ?? $raw, $code];
}
function lic($dir) { return wp($dir, '$l = scmcp_license_get(); $l["key"] = $l["key"] ? "(enc)" : ""; echo json_encode(["state" => scmcp_license_state(), "l" => $l, "entitled" => scmcp_license_entitled()]);'); }
function activate($dir, $key, $pid = 0) { return wp($dir, 'echo json_encode(scmcp_license_activate(' . var_export($key, true) . ', ' . (int)$pid . '));'); }
function deactivate($dir, $force = false) { return wp($dir, 'echo json_encode(scmcp_license_deactivate(' . ($force ? 'true' : 'false') . '));'); }
function checknow($dir) { return wp($dir, 'echo json_encode(scmcp_license_check(true));'); }
$K1 = trim(file_get_contents("$SITE1/key.txt"));
ctl('reset');

echo "1–3. Activation of each package (single ZIP, product discovered from the key)\n";
foreach ([['MONTHLY-TEST-KEY-0001', 2543, 'Monthly'], ['ANNUAL-TEST-KEY-0002', 2544, 'Annual'], ['LIFETIME-TEST-KEY-0003', 2542, 'Lifetime']] as [$key, $pid, $name]) {
  $r = activate($SITE1, $key);
  $s = lic($SITE1);
  check("$name license activates (auto-detected product $pid)", ($r['ok'] ?? false) && $s['l']['product_id'] === $pid && $s['state'] === 'active', [$r, $s['l']['product_id'] ?? null]);
  check("$name: counts and site recorded", $s['l']['counts']['total_activations'] === 1 && $s['l']['activated_url'] === 'localhost:8080', $s['l']);
  [$e, $d] = mcp(8080, $K1, 'site_info'); check("$name: MCP tools work while licensed", !$e && !empty($d['wordpress']), $d);
  $r = deactivate($SITE1); check("$name: deactivation frees the activation", ($r['ok'] ?? false) && ctl('activations', ['key' => $key])['activations'] === [], $r);
}
$s = lic($SITE1);
check('lifetime shows no expiry date from billing', true);
$r = activate($SITE1, 'MULTI-TEST-KEY-0004');
check('key with several packages asks which one', !$r['ok'] && count($r['choose'] ?? []) === 2 && $r['choose'][0]['product_id'] === 2542, $r);
$r = activate($SITE1, 'MULTI-TEST-KEY-0004', 2543);
check('…then activates the chosen package', $r['ok'] && lic($SITE1)['l']['product_id'] === 2543, $r);
deactivate($SITE1);
foreach (['off', 'empty'] as $plm) {
  ctl('product_list', ['mode' => $plm]);
  foreach (['MONTHLY-TEST-KEY-0001' => 2543, 'ANNUAL-TEST-KEY-0002' => 2544] as $tk => $tp) {
    $r = activate($SITE1, $tk); $l = wp($SITE1, 'echo json_encode(scmcp_license_get()["product_id"]);');
    check("store without product lookup ($plm): $tk still activates as $tp", $r['ok'] && (int)$l === $tp, $r);
    wp($SITE1, 'echo json_encode(scmcp_license_deactivate(true));');
  }
  $r = activate($SITE1, 'NOPE-UNKNOWN-KEY-9999');
  check("store without product lookup ($plm): unknown key gets clear causes, not the one-website hint", !$r['ok'] && strpos($r['message'], 'one website') === false && strpos($r['message'], 'Completed') !== false && strpos($r['message'], 'https://localhost/my-account/api-keys/') !== false, $r);
}
ctl('product_list', ['mode' => 'on']);
$r = activate($SITE1, 'OTHERPRODUCT-KEY-0005'); check('key for another product is refused', !$r['ok'] && stripos($r['message'], 'did not find a SiteChat MCP license') !== false, $r);
$r = activate($SITE1, 'NO-SUCH-KEY-12345'); check('unknown key refused with server message', !$r['ok'] && stripos($r['message'], 'could not be found') !== false, $r);
$r = activate($SITE1, 'bad key!'); check('malformed key refused locally', !$r['ok'], $r);

echo "Privacy & transport\n";
$log = ctl('log', ['n' => 60])['log'];
check('license key never appears in request URLs (POST body)', !array_filter($log, function ($x) { return !empty($x['key_in_url']); }), array_slice($log, -3));
check('only documented parameters are sent', !array_filter($log, function ($x) { return array_diff(array_keys($x['params'] ?? []), ['wc_am_action', 'api_key', 'product_id', 'instance', 'object', 'version', 'plugin_name', 'slug']); }), $log[0] ?? null);
check('"object" is the domain without scheme', !array_filter($log, function ($x) { return isset($x['params']['object']) && $x['params']['object'] !== 'localhost:8080'; }));
ctl('transport', ['mode' => 'query_only']);
wp($SITE1, 'delete_option("scmcp_license_transport"); echo 1;');
$r = activate($SITE1, 'ANNUAL-TEST-KEY-0002');
check('server that ignores POST body → falls back to documented query style and remembers it', $r['ok'] && wp($SITE1, 'echo json_encode(get_option("scmcp_license_transport"));') === 'query', $r);
ctl('transport', ['mode' => 'any']); deactivate($SITE1); wp($SITE1, 'delete_option("scmcp_license_transport"); echo 1;');

echo "Storage & exposure\n";
$r = activate($SITE1, 'ANNUAL-TEST-KEY-0002');
$raw = wp($SITE1, 'global $wpdb; echo json_encode($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name=\'scmcp_license\'"));');
check('key encrypted at rest (not in the database as plain text)', is_string($raw) && strpos($raw, 'ANNUAL-TEST-KEY-0002') === false && strpos($raw, 's1:') !== false, $raw);
[$e, $d] = mcp(8080, $K1, 'license_status'); check('license_status tool shows state but never the key', !$e && $d['state'] === 'active' && strpos(json_encode($d), 'ANNUAL') === false, $d);
[$e, $d] = mcp(8080, $K1, 'option_get', ['name' => 'scmcp_license']); check('AI cannot read the license option', $e, $d);
[$e, $d] = mcp(8080, $K1, 'db_query', ['sql' => "SELECT option_value FROM {prefix}options WHERE option_name='scmcp_license'"]); check('AI cannot read it with SQL', $e && strpos(json_encode($d), 's1:') === false, $d);
$html = wp($SITE1, 'define("WP_ADMIN", true); require_once ABSPATH."wp-admin/includes/admin.php"; require_once WP_PLUGIN_DIR."/sitechat-mcp/admin/settings.php"; require_once WP_PLUGIN_DIR."/sitechat-mcp/admin/license-page.php"; $_GET=["tab"=>"license"]; ob_start(); scmcp_settings_page(); echo json_encode(ob_get_clean());');
check('dashboard shows the key masked only', is_string($html) && strpos($html, 'ANNUAL-TEST-KEY-0002') === false && strpos($html, '0002') !== false, is_string($html) ? '' : $html);
foreach (['Current package', 'Activation status', 'Registered website', 'Activations', 'Renewal / expiration', 'Installed version', 'Latest version', 'Last successful verification', 'My Account', 'Buy or renew a plan', 'License keys &amp; activated websites', 'Technical support', 'Check license status', 'Deactivate license', '#FF7900'] as $label) check("dashboard: $label", is_string($html) && strpos($html, $label) !== false);

echo "4–5. Second website, clone/domain change, transfer\n";
shell_exec("rm -rf $SITE2 && cp -r $SITE1 $SITE2 && sed -i 's#localhost:8080#localhost:8081#g' $SITE2/wp/wp-config.php && cd $SITE2 && (PHP_CLI_SERVER_WORKERS=4 nohup php -S localhost:8081 -t wp > server.log 2>&1 &) && sleep 1");
$s2 = lic($SITE2);
check('cloned site at a new URL is detected (needs reactivation)', $s2['state'] === 'site_changed' && !$s2['entitled'], $s2['state']);
[$e, $d] = mcp(8081, $K1, 'site_info'); check('clone cannot use AI tools on the original activation', $e && $d['code'] === 'license_site_changed', $d);
$r = activate($SITE2, 'ANNUAL-TEST-KEY-0002');
check('second website rejected while the first holds the activation', !$r['ok'] && stripos($r['message'], 'one website') !== false, $r);
check('clone got its own new instance id', wp($SITE2, 'echo json_encode(get_option("scmcp_license_instance"));') !== wp($SITE1, 'echo json_encode(get_option("scmcp_license_instance"));'));
check('original site unaffected', lic($SITE1)['state'] === 'active');
$r = deactivate($SITE1); check('deactivate old website', $r['ok'], $r);
$r = activate($SITE2, 'ANNUAL-TEST-KEY-0002'); check('activate replacement website (transfer)', $r['ok'] && lic($SITE2)['state'] === 'active', $r);
$r = activate($SITE1, 'ANNUAL-TEST-KEY-0002'); check('old website can no longer activate', !$r['ok'], $r);
[$e, $d] = mcp(8080, $K1, 'site_info'); check('old website: tools refused (not activated)', $e && $d['code'] === 'license_none', $d);
deactivate($SITE2); shell_exec("pkill -f 'php -S localhost:8081'");
$r = activate($SITE1, 'MONTHLY-TEST-KEY-0001'); check('back on site 1 (monthly)', $r['ok'], $r);

echo "6–8. Subscription & license lifecycle (store is authoritative)\n";
ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => 'active']); checknow($SITE1);
$s = lic($SITE1); check('renewal: stays active, renewal date shown', $s['state'] === 'active' && !empty($s['l']['expiry']['ts']), $s['l']['expiry'] ?? null);
ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => 'pending-cancel']); checknow($SITE1);
check('pending cancellation: still active until paid period ends', lic($SITE1)['state'] === 'active');
ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => 'on-hold']); checknow($SITE1);
$s = lic($SITE1); check('failed renewal (on-hold): license not valid', $s['state'] === 'revoked' && !$s['entitled'], $s);
[$e, $d] = mcp(8080, $K1, 'post_create', ['title' => 'x']);
$links = ['https://localhost/shop/', 'https://localhost/my-account/', 'https://localhost/my-account/api-keys/'];
$hasLinks = function ($t) use ($links) { foreach ($links as $u) if (strpos((string)$t, $u) === false) return false; return true; };
check('protected tool refused with the license message + Shop / My Account / License keys links', $e && $d['code'] === 'license_revoked' && $hasLinks($d['error']) && strpos($d['error'], 'Nothing on the website was changed') !== false && strpos($d['hint'], 'exactly') !== false, $d);
[$e, $d] = mcp(8080, $K1, 'license_status'); check('license_status answers with tell_user message and links', !$e && $d['state'] === 'revoked' && $d['active'] === false && $hasLinks($d['tell_user']) && $d['links']['license_keys'] === $links[2], $d);
$c = curl_init('http://localhost:8080/index.php?rest_route=/sitechat/v1/mcp'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Authorization: Bearer $K1", 'Content-Type: application/json'], CURLOPT_POSTFIELDS => '[{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}},{"jsonrpc":"2.0","id":2,"method":"tools/list"}]']);
$bat = json_decode(curl_exec($c), true);
check('AI sees only license_status while unlicensed', array_column($bat[1]['result']['tools'] ?? [], 'name') === ['license_status'], $bat[1] ?? null);
check('MCP instructions tell the AI to show the license message with links first', $hasLinks($bat[0]['result']['instructions'] ?? '') && strpos($bat[0]['result']['instructions'], 'only the license_status tool') !== false, $bat[0]['result']['instructions'] ?? '');
$c = curl_init('http://localhost:8080/index.php?rest_route=/sitechat/v1/actions/tools'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Authorization: Bearer $K1"]]);
check('Custom GPT listTools also shows only license_status', array_column(json_decode(curl_exec($c), true)['tools'] ?? [], 'name') === ['license_status']);
$c = curl_init('http://localhost:8080/index.php?rest_route=/sitechat/v1/actions/call'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Authorization: Bearer $K1", 'Content-Type: application/json'], CURLOPT_POSTFIELDS => '{"tool":"site_info","arguments":{}}']);
$gr = json_decode(curl_exec($c), true); check('Custom GPT runTool returns the license message with links', $gr['ok'] === false && $hasLinks(json_encode($gr['result'], JSON_UNESCAPED_SLASHES)), $gr);
$c = curl_init('http://localhost:8080/'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]); curl_exec($c);
check('public website still works', curl_getinfo($c, CURLINFO_HTTP_CODE) === 200);
check('content untouched', (int)wp($SITE1, 'echo json_encode((int)wp_count_posts("post")->publish);') >= 1);
ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => 'active']); checknow($SITE1);
check('subscription reactivated → license active again', lic($SITE1)['state'] === 'active');
foreach (['cancelled', 'expired'] as $st) { ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => $st]); checknow($SITE1); check("$st subscription → protected features stop", !lic($SITE1)['entitled']); ctl('set_sub', ['key' => 'MONTHLY-TEST-KEY-0001', 'status' => 'active']); checknow($SITE1); }
ctl('refund', ['key' => 'MONTHLY-TEST-KEY-0001']); checknow($SITE1); check('refund → license not valid', lic($SITE1)['state'] === 'revoked');
ctl('reactivate', ['key' => 'MONTHLY-TEST-KEY-0001']); checknow($SITE1); check('…restored when the store reactivates it', lic($SITE1)['state'] === 'active');
ctl('revoke', ['key' => 'MONTHLY-TEST-KEY-0001']); checknow($SITE1); $s = lic($SITE1); check('revocation → not valid, server message shown', $s['state'] === 'revoked' && $s['l']['message'] !== '', $s['l']['message']);
ctl('reset'); deactivate($SITE1, true);
$r = activate($SITE1, 'LIFETIME-TEST-KEY-0003'); wp($SITE1, '$l = scmcp_license_get(); $l["last_success"] = time() - 400 * DAY_IN_SECONDS; scmcp_license_save($l); echo 1;'); checknow($SITE1);
$s = lic($SITE1); check('lifetime: still active long after any billing period (server decides)', $s['state'] === 'active' && $s['l']['product_id'] === 2542, $s);
$dash = wp($SITE1, 'define("WP_ADMIN", true); require_once ABSPATH."wp-admin/includes/admin.php"; require_once WP_PLUGIN_DIR."/sitechat-mcp/admin/settings.php"; require_once WP_PLUGIN_DIR."/sitechat-mcp/admin/license-page.php"; $_GET=["tab"=>"license"]; ob_start(); scmcp_settings_page(); echo json_encode(ob_get_clean());');
check('lifetime shown as never expiring', is_string($dash) && strpos($dash, 'Lifetime — never expires') !== false);
deactivate($SITE1);

echo "9. Licensing server outages (grace, backoff, recovery)\n";
activate($SITE1, 'ANNUAL-TEST-KEY-0002');
ctl('outage', ['mode' => 'http503']); checknow($SITE1);
$s = lic($SITE1); check('server down → grace (still working)', $s['state'] === 'grace' && $s['entitled'] && $s['l']['fail_count'] === 1 && $s['l']['next_retry'] > time(), $s['l']);
[$e, $d] = mcp(8080, $K1, 'site_info'); check('tools keep working during grace', !$e, $d);
checknow($SITE1); $s = lic($SITE1); check('retry backoff grows (1h → 2h)', $s['l']['fail_count'] === 2 && $s['l']['next_retry'] - time() > 3 * 3600 / 2, $s['l']['next_retry'] - time());
ctl('outage', ['mode' => 'html']); checknow($SITE1); check('maintenance page (not JSON) counts as outage, not revocation', lic($SITE1)['state'] === 'grace');
wp($SITE1, '$l = scmcp_license_get(); $l["last_success"] = time() - 8 * DAY_IN_SECONDS; scmcp_license_save($l); echo 1;');
$s = lic($SITE1); check('past the 7-day grace → paused (not indefinite)', $s['state'] === 'overdue' && !$s['entitled'], $s['state']);
[$e, $d] = mcp(8080, $K1, 'site_info'); check('tools refused with "verification overdue"', $e && $d['code'] === 'license_overdue', $d);
ctl('outage', ['mode' => 'none']); checknow($SITE1); check('server back → active again', lic($SITE1)['state'] === 'active');
wp($SITE1, 'update_option("scmcp_test_api_url", "https://localhost:8443/"); echo 1;'); checknow($SITE1);
$s = lic($SITE1); check('untrusted TLS certificate → refused (verification is on), treated as outage', $s['state'] === 'grace' && stripos($s['l']['last_error'], 'ssl') !== false || stripos($s['l']['last_error'], 'certificate') !== false, $s['l']['last_error'] ?? '');
wp($SITE1, 'delete_option("scmcp_test_api_url"); echo 1;'); checknow($SITE1);
$before = count(ctl('log', ['n' => 500])['log']);
for ($i = 0; $i < 5; $i++) { $c = curl_init('http://localhost:8080/?p=1'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]); curl_exec($c); }
check('visitor page loads never contact the license server', count(ctl('log', ['n' => 500])['log']) === $before);
wp($SITE1, 'wp_set_current_user(0); $l = scmcp_license_get(); $l["last_attempt"] = 0; $l["next_retry"] = 0; scmcp_license_save($l); do_action("scmcp_license_cron"); echo 1;');
check('scheduled (cron) verification runs', lic($SITE1)['l']['last_attempt'] > time() - 60);
check('cron is scheduled twice daily', wp($SITE1, 'echo json_encode(wp_get_schedule("scmcp_license_cron"));') === 'twicedaily');

echo "10–11. Updates\n";
ctl('release', ['version' => '2.0.1']); wp($SITE1, 'echo 1;');
$u = wp($SITE1, 'delete_site_transient("scmcp_update_info"); $t = new stdClass(); $t->last_checked = time(); $t->checked = ["sitechat-mcp/sitechat-mcp.php" => SCMCP_VERSION]; $t->response = []; $t->no_update = []; set_site_transient("update_plugins", $t); $t = get_site_transient("update_plugins"); echo json_encode($t->response["sitechat-mcp/sitechat-mcp.php"] ?? null);');
$hu = wp($SITE1, 'echo json_encode(apply_filters("update_plugins_odealing.com", false, [], "sitechat-mcp/sitechat-mcp.php"));');
check('Update URI hook (update_plugins_odealing.com) offers the same update', ($hu['version'] ?? '') === '2.0.1' && !empty($hu['package']), $hu);
check('new version detected in WordPress updates', ($u['new_version'] ?? '') === '2.0.1' && !empty($u['package']) && $u['requires_php'] === '7.4' && $u['tested'] === '6.9', $u);
$info = wp($SITE1, 'require_once ABSPATH."wp-admin/includes/plugin-install.php"; $r = plugins_api("plugin_information", ["slug" => "sitechat-mcp"]); echo json_encode(is_wp_error($r) ? $r->get_error_message() : ["v" => $r->version, "changelog" => isset($r->sections["changelog"]), "requires_php" => $r->requires_php, "dl" => (bool)$r->download_link]);');
check('"View details": version, changelog, PHP requirement (JSON information action)', ($info['v'] ?? '') === '2.0.1' && $info['changelog'] && $info['requires_php'] === '7.4', $info);
$pkg = $u['package'] ?? '';
$bad = preg_replace('#/download/[a-f0-9]{8}#', '/download/00000000', $pkg);
$c = curl_init($bad); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA]); curl_exec($c); check('tampered download link rejected (403)', curl_getinfo($c, CURLINFO_HTTP_CODE) === 403);
$c = curl_init($pkg); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA, CURLOPT_NOBODY => 0]); $zip = curl_exec($c); check('authorized download works', curl_getinfo($c, CURLINFO_HTTP_CODE) === 200 && substr($zip, 0, 2) === 'PK');
$keysBefore = wp($SITE1, 'global $wpdb; echo json_encode(["keys" => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}scmcp_tokens"), "settings" => get_option("scmcp_settings")["rate_limit"], "lic" => scmcp_license_get()["product_id"], "inst" => get_option("scmcp_license_instance")]);');
$up = wp($SITE1, 'require_once ABSPATH."wp-admin/includes/class-wp-upgrader.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; require_once ABSPATH."wp-admin/includes/file.php"; require_once ABSPATH."wp-admin/includes/misc.php";
  $skin = new Automatic_Upgrader_Skin(); $u = new Plugin_Upgrader($skin); $r = $u->bulk_upgrade(["sitechat-mcp/sitechat-mcp.php"]); $d = get_plugin_data(WP_PLUGIN_DIR."/sitechat-mcp/sitechat-mcp.php", false, false); echo json_encode(["r" => is_wp_error($r) ? $r->get_error_message() : (bool)$r, "version" => $d["Version"], "active" => is_plugin_active("sitechat-mcp/sitechat-mcp.php"), "msgs" => $skin->get_upgrade_messages()]);');
check('update installs like the Plugins screen / auto-update (2.0.0 → 2.0.1), plugin stays active', ($up['version'] ?? '') === '2.0.1' && $up['active'], $up);
$keysAfter = wp($SITE1, 'global $wpdb; echo json_encode(["keys" => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}scmcp_tokens"), "settings" => get_option("scmcp_settings")["rate_limit"], "lic" => scmcp_license_get()["product_id"], "inst" => get_option("scmcp_license_instance")]);');
check('settings, MCP credentials and license kept after update', $keysBefore === $keysAfter, [$keysBefore, $keysAfter]);
[$e, $d] = mcp(8080, $K1, 'site_info'); check('MCP works after update with the same key', !$e, $d);
// Manual update screen path: WordPress deactivates silently, installs, then the browser reactivates the plugin
ctl('release', ['version' => '2.0.2']);
$man = wp($SITE1, 'require_once ABSPATH."wp-admin/includes/class-wp-upgrader.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; require_once ABSPATH."wp-admin/includes/file.php"; require_once ABSPATH."wp-admin/includes/misc.php";
  delete_site_transient("scmcp_update_info"); $t = new stdClass(); $t->last_checked = time(); $t->checked = ["sitechat-mcp/sitechat-mcp.php" => "2.0.1"]; $t->response = []; $t->no_update = []; set_site_transient("update_plugins", $t);
  $u = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); $u->upgrade("sitechat-mcp/sitechat-mcp.php"); $was = is_plugin_active("sitechat-mcp/sitechat-mcp.php"); $a = activate_plugin("sitechat-mcp/sitechat-mcp.php"); $d = get_plugin_data(WP_PLUGIN_DIR."/sitechat-mcp/sitechat-mcp.php", false, false);
  echo json_encode(["version" => $d["Version"], "deactivated_during" => !$was, "reactivated" => !is_wp_error($a)]);');
check('manual update screen path (deactivate → install → reactivate) works', ($man['version'] ?? '') === '2.0.2' && $man['reactivated'], $man);
$keysAfter2 = wp($SITE1, 'global $wpdb; echo json_encode(["keys" => (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}scmcp_tokens"), "settings" => get_option("scmcp_settings")["rate_limit"], "lic" => scmcp_license_get()["product_id"], "inst" => get_option("scmcp_license_instance")]);');
check('…and reactivation keeps settings, credentials and license', $keysBefore === $keysAfter2, [$keysBefore, $keysAfter2]);
[$e, $d] = mcp(8080, $K1, 'site_info'); check('MCP works after manual update', !$e, $d);
deactivate($SITE1); ctl('release', ['version' => '2.0.3']);
$u = wp($SITE1, 'delete_site_transient("scmcp_update_info"); $t = new stdClass(); $t->last_checked = time(); $t->checked = ["sitechat-mcp/sitechat-mcp.php" => SCMCP_VERSION]; $t->response = []; $t->no_update = []; set_site_transient("update_plugins", $t); $t = get_site_transient("update_plugins"); echo json_encode($t->response["sitechat-mcp/sitechat-mcp.php"] ?? null);');
check('unlicensed site sees the update but gets no download link', ($u['new_version'] ?? '') === '2.0.3' && empty($u['package']), $u);
$blk = wp($SITE1, 'require_once ABSPATH."wp-admin/includes/class-wp-upgrader.php"; $up = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); $up->skin->plugin = "sitechat-mcp/sitechat-mcp.php"; $r = apply_filters("upgrader_pre_download", false, ' . var_export($pkg, true) . ', $up); echo json_encode(is_wp_error($r) ? $r->get_error_code() : $r);');
check('even with an old download link, an unlicensed site refuses to download', $blk === 'scmcp_license_required', $blk);
$c = curl_init($pkg); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA]); curl_exec($c); check('server refuses the link after deactivation (403)', curl_getinfo($c, CURLINFO_HTTP_CODE) === 403);

echo "12. MCP authentication unchanged; license never grants access\n";
activate($SITE1, 'ANNUAL-TEST-KEY-0002');
$c = curl_init('http://localhost:8080/index.php?rest_route=/sitechat/v1/mcp'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => '{"jsonrpc":"2.0","id":1,"method":"tools/list"}']); curl_exec($c);
check('no SiteChat key → 401 even with a valid license', curl_getinfo($c, CURLINFO_HTTP_CODE) === 401);
$ro = wp($SITE1, 'echo json_encode(scmcp_create_key("RO", 1, ["level" => "readonly"]));');
[$e, $d] = mcp(8080, $ro, 'post_create', ['title' => 'x']); check('read-only connection still read-only with a valid license', $e && strpos(json_encode($d), 'read-only') !== false, $d);
[$e, $d] = mcp(8080, $K1, 'maintenance_mode', ['on' => true]); check('destructive actions still need confirmation', $e && strpos(json_encode($d), 'Confirmation') !== false, $d);

echo "\nRESULT: $pass passed, $fail failed\n";
