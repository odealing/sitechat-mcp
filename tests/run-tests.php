<?php
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
update_option('scmcp_settings', scmcp_default_settings()); update_option('scmcp_db_version', SCMCP_VERSION);
do_action('plugins_loaded'); do_action('rest_api_init');

$pass = 0; $fail = 0;
function check($name, $cond, $info = '') { global $pass, $fail; if ($cond) { $pass++; echo "  ✓ $name\n"; } else { $fail++; echo "  ✗ $name  $info\n"; } }
function mcp($body, $token = '', $key = null) {
  $_SERVER['HTTP_AUTHORIZATION'] = $token ? "Bearer $token" : '';
  $r = new WP_REST_Request('POST', '/sitechat/v1/mcp'); $r->body = is_string($body) ? $body : json_encode($body);
  if ($key !== null) $r->params['key'] = $key;
  return scmcp_handle($r);
}
function form($route, $fields, $headers = []) { $r = new WP_REST_Request('POST', $route); $r->body = http_build_query($fields); $r->headers = ['content-type' => 'application/x-www-form-urlencoded'] + $headers; return $r; }
function enc($d) { return json_decode(json_encode($d), true); }

echo "Routes\n";
foreach (['/sitechat/v1/mcp', '/sitechat/v1/oauth/register', '/sitechat/v1/oauth/token', '/sitechat/v1/oauth/protected-resource'] as $rt) check("route $rt registered", isset($GLOBALS['__routes'][$rt]));

echo "Unauthenticated\n";
$r = mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
check('401 without token', $r->status === 401);
check('WWW-Authenticate points to resource metadata', strpos($r->headers['WWW-Authenticate'] ?? '', 'resource_metadata="https://example.com/wp-json/sitechat/v1/oauth/protected-resource"') !== false, $r->headers['WWW-Authenticate'] ?? '');
$prm = scmcp_prm_metadata(); check('PRM resource = MCP url', $prm['resource'] === 'https://example.com/wp-json/sitechat/v1/mcp');
$as = scmcp_as_metadata(); check('AS metadata has PKCE S256 + registration', $as['code_challenge_methods_supported'] === ['S256'] && !empty($as['registration_endpoint']));

echo "Dynamic client registration\n";
$req = new WP_REST_Request('POST', '/oauth/register'); $req->body = json_encode(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none']);
$reg = scmcp_oauth_register($req); $client = $reg->data['client_id'] ?? '';
check('201 + client_id', $reg->status === 201 && strpos($client, 'scmcp_') === 0);
$bad = new WP_REST_Request('POST', '/oauth/register'); $bad->body = json_encode(['redirect_uris' => ['http://evil.com/cb']]);
check('rejects non-https redirect', scmcp_oauth_register($bad)->status === 400);
$local = new WP_REST_Request('POST', '/oauth/register'); $local->body = json_encode(['redirect_uris' => ['http://localhost:6274/oauth/callback']]);
check('allows http://localhost (desktop apps)', scmcp_oauth_register($local)->status === 201);

echo "Authorization code + PKCE\n";
$verifier = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$code = bin2hex(random_bytes(24));
set_transient('scmcp_code_' . hash('sha256', $code), ['client_id' => $client, 'user_id' => 1, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'challenge' => $challenge, 'resource' => '']);
$wrong = scmcp_oauth_token(form('/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => 'wrong-verifier']));
check('wrong PKCE verifier rejected', $wrong->status === 400 && $wrong->data['error'] === 'invalid_grant');
check('code is single-use (consumed after failed attempt)', get_transient('scmcp_code_' . hash('sha256', $code)) === false);
set_transient('scmcp_code_' . hash('sha256', $code), ['client_id' => $client, 'user_id' => 1, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'challenge' => $challenge, 'resource' => '']);
$tok = scmcp_oauth_token(form('/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $verifier]));
check('valid exchange returns tokens', $tok->status === 200 && strlen($tok->data['access_token']) === 64 && !empty($tok->data['refresh_token']), json_encode($tok->data));
$again = scmcp_oauth_token(form('/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client, 'code_verifier' => $verifier]));
check('code replay rejected', $again->status === 400);
$access = $tok->data['access_token']; $refresh = $tok->data['refresh_token'];
$other = scmcp_oauth_token(form('/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => 'scmcp_nope']));
check('refresh with unknown client rejected', $other->status === 401);
$ref = scmcp_oauth_token(form('/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client]));
check('refresh issues new tokens', $ref->status === 200 && $ref->data['access_token'] !== $access);
$reuse = scmcp_oauth_token(form('/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client]));
check('old refresh token is rotated out', $reuse->status === 400);
$access = $ref->data['access_token'];

echo "MCP protocol\n";
$r = mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]], $access);
$d = enc($r->data);
check('initialize ok', $r->status === 200 && $d['result']['protocolVersion'] === '2025-06-18' && isset($d['result']['capabilities']['tools']), json_encode($d));
check('session id header', !empty($r->headers['Mcp-Session-Id']));
check('capabilities.logging encodes as {} not []', strpos(json_encode($r->data), '"logging":{}') !== false);
check('unknown protocol version falls back', enc(mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']], $access)->data)['result']['protocolVersion'] === '2025-06-18');
$n = mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $access);
check('notification → 202 no body', $n->status === 202 && $n->data === null);
check('ping', enc(mcp(['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping'], $access)->data)['id'] === 'p');
check('unknown method → -32601', enc(mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'foo/bar'], $access)->data)['error']['code'] === -32601);
check('bad JSON → -32700', mcp('{not json', $access)->status === 400);
$b = enc(mcp([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']], $access)->data);
check('batch returns only request responses', is_array($b) && count($b) === 2 && $b[1]['id'] === 2);

echo "tools/list\n";
$rawList = mcp(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $access)->data;
file_put_contents(__DIR__ . '/tools.json', wp_json_encode($rawList['result']['tools'], JSON_PRETTY_PRINT));
$list = enc($rawList)['result']['tools'];
check('tools listed: ' . count($list) . ' of ' . count(scmcp_all_tools()) . ' registered', count($list) > (getenv('ADMIN') ? 45 : 20));
$names = array_column($list, 'name');
check('tool names unique', count($names) === count(array_unique($names)));
check('names are valid identifiers', !array_filter($names, function ($n) { return !preg_match('/^[a-z][a-z0-9_]{1,63}$/', $n); }));
$danger = array_values(array_filter($list, function ($t) { return $t['annotations']['destructiveHint']; }));
check('destructive tools require confirm', !array_filter($danger, function ($t) { return !in_array('confirm', $t['inputSchema']['required'] ?? [], true); }));
check('gated tools hidden (db_write, files, core_update off by default)', !array_intersect(['db_write', 'files', 'file_write', 'core_update'], $names));
check('plugin-specific tools hidden when plugin inactive (woo, jetpack)', !array_intersect(['woo_products', 'jetpack_modules'], $names));

echo "tools/call guards\n";
$c = enc(mcp(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'maintenance_mode', 'arguments' => ['on' => true]]], $access)->data)['result'];
check('destructive call without confirm is refused', $c['isError'] && strpos($c['content'][0]['text'], 'Confirmation required') !== false);
check('nothing changed', empty(get_option('scmcp_maintenance')['on']));
$c = enc(mcp(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'maintenance_mode', 'arguments' => ['on' => true, 'confirm' => true]]], $access)->data)['result'];
check('with confirm=true it runs', !$c['isError'] && get_option('scmcp_maintenance')['on'] === true, $c['content'][0]['text']);
$c = enc(mcp(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => []]], $access)->data)['result'];
check('unknown tool → isError', $c['isError']);
$c = enc(mcp(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'seo_get', 'arguments' => []]], $access)->data)['result'];
check('missing required argument → isError', $c['isError'] && strpos($c['content'][0]['text'], 'Missing required argument: id') !== false);
$log = $GLOBALS['wpdb']->get_results("SELECT tool, ok FROM wp_scmcp_log", ARRAY_A);
check('actions are logged', count($log) >= 1 && $log[0]['tool'] === 'maintenance_mode', json_encode($log));

echo "Read-only mode & permissions\n";
echo "  (read-only mode is tested in a separate run)\n";
echo "\nRESULT: $pass passed, $fail failed\n";
