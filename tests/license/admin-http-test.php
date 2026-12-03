<?php
/** License tab forms over real HTTP: admin login cookie, nonces, capability checks. Usage: php admin-http-test.php /tmp/lic-site1 */
[$_, $SITE] = $argv + [null, '/tmp/lic-site1'];
$CA = '/tmp/lic/bundle.pem';
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . substr(is_string($i) ? $i : json_encode($i), 0, 400) . "\n"; } }
function wp($php) { global $SITE; $o = shell_exec('cd ' . escapeshellarg($SITE) . ' && php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"]="localhost:8080"; require "wp/wp-load.php"; ' . $php) . ' 2>&1'); $j = json_decode((string)$o, true); return $j === null ? $o : $j; }
function ctl($op, $a = []) { global $CA; $c = curl_init('https://localhost/__control'); curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode(['op' => $op] + $a), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => 1, CURLOPT_CAINFO => $CA]); return json_decode(curl_exec($c), true); }
/** Log a user in: returns [cookie header, license nonce] made with the same session token WordPress will see. */
function login($uid) {
  return wp('$exp = time() + 3600; $tok = WP_Session_Tokens::get_instance(' . $uid . ')->create($exp);
    $c = wp_generate_auth_cookie(' . $uid . ', $exp, "logged_in", $tok); $a = wp_generate_auth_cookie(' . $uid . ', $exp, "auth", $tok);
    $_COOKIE[LOGGED_IN_COOKIE] = $c; wp_set_current_user(' . $uid . ');
    echo json_encode(["cookie" => LOGGED_IN_COOKIE . "=" . rawurlencode($c) . "; " . AUTH_COOKIE . "=" . rawurlencode($a), "nonce" => wp_create_nonce("scmcp_license")]);');
}
function post($cookie, $fields) {
  $c = curl_init('http://localhost:8080/wp-admin/admin-post.php');
  curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_HTTPHEADER => ["Cookie: $cookie"], CURLOPT_TIMEOUT => 60]);
  $r = curl_exec($c); return [curl_getinfo($c, CURLINFO_HTTP_CODE), $r];
}
function page($cookie) { $c = curl_init('http://localhost:8080/wp-admin/options-general.php?page=sitechat-mcp&tab=license'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Cookie: $cookie"], CURLOPT_TIMEOUT => 60]); return [curl_getinfo($c, CURLINFO_HTTP_CODE) ?: 0, curl_exec($c), $c]; }

ctl('reset');
wp('wp_set_current_user(1); scmcp_license_deactivate(true); echo 1;');
$adm = login(1);
[$code, $html] = (function ($c) { $h = curl_init('http://localhost:8080/wp-admin/options-general.php?page=sitechat-mcp&tab=license'); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Cookie: $c"]]); $b = curl_exec($h); return [curl_getinfo($h, CURLINFO_HTTP_CODE), $b]; })($adm['cookie']);
check('admin can open the License tab', $code === 200 && strpos($html, 'SiteChat MCP License') !== false, $code);
check('form carries a nonce', strpos($html, 'name="_wpnonce"') !== false);
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'activate', 'license_key' => 'ANNUAL-TEST-KEY-0002', 'product_id' => 0, '_wpnonce' => $adm['nonce']]);
check('activate through the form (redirect back)', $code === 302 && strpos($r, 'tab=license') !== false && wp('echo json_encode(scmcp_license_state());') === 'active', [$code, substr($r, 0, 200)]);
[$code, $html] = (function ($c) { $h = curl_init('http://localhost:8080/wp-admin/options-general.php?page=sitechat-mcp&tab=license'); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Cookie: $c"]]); return [curl_getinfo($h, CURLINFO_HTTP_CODE), curl_exec($h)]; })($adm['cookie']);
check('result message shown, key masked, never in page source', strpos($html, 'License activated') !== false && strpos($html, 'ANNUAL-TEST-KEY-0002') === false, '');
check('no license key in any script on the page', !preg_match('/<script[^>]*>[^<]*ANNUAL/i', $html));
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'deactivate']);
check('missing nonce → refused, license unchanged', $code === 403 && wp('echo json_encode(scmcp_license_state());') === 'active', $code);
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'deactivate', '_wpnonce' => 'abc123']);
check('wrong nonce → refused', $code === 403);
$sub = wp('$u = wp_insert_user(["user_login" => "sub" . wp_rand(), "user_pass" => wp_generate_password(), "role" => "editor"]); echo json_encode($u);');
$ed = login((int)$sub);
[$code, $r] = post($ed['cookie'], ['action' => 'scmcp_license', 'do' => 'deactivate', '_wpnonce' => $ed['nonce']]);
check('editor (no manage_options) cannot change the license', $code === 403 && wp('echo json_encode(scmcp_license_state());') === 'active', $code);
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'check', '_wpnonce' => $adm['nonce']]);
check('check status through the form', $code === 302);
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'grace', 'grace_days' => 99, '_wpnonce' => $adm['nonce']]);
check('grace period capped at 14 days', wp('echo json_encode(scmcp_setting("license_grace_days"));') === 14);
[$code, $r] = post($adm['cookie'], ['action' => 'scmcp_license', 'do' => 'deactivate', '_wpnonce' => $adm['nonce']]);
check('deactivate through the form', $code === 302 && wp('echo json_encode(scmcp_license_state());') === 'none');
$plug = (function ($c) { $h = curl_init('http://localhost:8080/wp-admin/plugins.php'); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Cookie: $c"]]); return curl_exec($h); })($adm['cookie']);
check('unlicensed notice on the Plugins screen links to the License tab', strpos($plug, 'SiteChat MCP:') !== false && strpos($plug, 'tab=license') !== false);
$dash = (function ($c) { $h = curl_init('http://localhost:8080/wp-admin/index.php'); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Cookie: $c"]]); return curl_exec($h); })($adm['cookie']);
check('no license nag on the main Dashboard', strpos($dash, 'SiteChat MCP:') === false);
echo "\nRESULT: $pass passed, $fail failed\n";
