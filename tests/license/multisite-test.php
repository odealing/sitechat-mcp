<?php
/** Multisite licensing on a real subdirectory network (tests/license/README.md). Usage: php multisite-test.php /tmp/lic-ms */
[$_, $D] = $argv + [null, '/tmp/lic-ms'];
$CA = '/tmp/lic/bundle.pem';
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . substr(is_string($i) ? $i : json_encode($i), 0, 500) . "\n"; } }
function ctl($op, $a = []) { global $CA; $c = curl_init('https://localhost/__control'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode(['op' => $op] + $a), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA]); return json_decode(curl_exec($c), true); }
/** Run PHP on blog $blog (1 = main, 2 = /site2/). */
function wp($blog, $php) { global $D; $o = shell_exec('cd ' . escapeshellarg($D) . ' && php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"]="localhost"; $_SERVER["REQUEST_URI"]="' . ($blog === 2 ? '/site2/' : '/') . '"; require "wp/wp-load.php"; wp_set_current_user(1); ' . $php) . ' 2>&1'); $j = json_decode((string)$o, true); return $j === null ? $o : $j; }
function mcp($path, $key, $tool) {
  $c = curl_init("http://localhost$path?rest_route=/sitechat/v1/mcp");
  curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => new stdClass()]])]);
  $raw = curl_exec($c); $r = json_decode($raw, true)['result'] ?? null; return [!empty($r['isError']), json_decode($r['content'][0]['text'] ?? 'null', true) ?? $raw];
}
ctl('reset');
$k1 = wp(1, 'echo json_encode(scmcp_create_key("ms1", 1));'); $k2 = wp(2, 'echo json_encode(scmcp_create_key("ms2", 1));');
check('both sites run SiteChat (network-activated)', is_string($k1) && is_string($k2) && strlen($k1) === 48 && strlen($k2) === 48, [$k1, $k2]);
check('each site has its own instance id and site address', wp(1, 'echo json_encode([get_option("scmcp_license_instance") ?: scmcp_license_instance(), scmcp_license_site_id()]);')[1] === 'localhost' && wp(2, 'echo json_encode(scmcp_license_site_id());') === 'localhost/site2');
$r = wp(1, 'echo json_encode(scmcp_license_activate("ANNUAL-TEST-KEY-0002"));'); check('activate on main site', $r['ok'], $r);
check('activation is per site: site 2 still unlicensed', wp(2, 'echo json_encode(scmcp_license_state());') === 'none');
[$e, $d] = mcp('/', $k1, 'site_info'); check('main site: tools work', !$e, $d);
[$e, $d] = mcp('/site2/', $k2, 'site_info'); check('site 2: tools refused (own license needed)', $e && $d['code'] === 'license_none', $d);
$r = wp(2, 'echo json_encode(scmcp_license_activate("ANNUAL-TEST-KEY-0002"));'); check('same 1-site license cannot activate a second network site', !$r['ok'], $r);
$r = wp(2, 'echo json_encode(scmcp_license_activate("LIFETIME-TEST-KEY-0003"));'); check('site 2 with its own license', $r['ok'], $r);
[$e, $d] = mcp('/site2/', $k2, 'site_info'); check('site 2: tools work now', !$e, $d);
check('network updates use the main site license (download allowed from site 2 context)', wp(2, 'echo json_encode(scmcp_license_entitled_for_updates());') === true);
wp(1, 'scmcp_license_deactivate(); echo 1;');
check('main site deactivated → network update downloads stop, site 2 keeps its own AI features', wp(2, 'echo json_encode([scmcp_license_entitled_for_updates(), scmcp_license_entitled()]);') === [false, true]);
check('license data stored per site (separate options)', wp(1, 'echo json_encode(scmcp_license_get()["status"]);') === 'none' && wp(2, 'echo json_encode(scmcp_license_get()["product_id"]);') === 2542);
wp(2, 'scmcp_license_deactivate(); echo 1;');
echo "\nRESULT: $pass passed, $fail failed\n";
