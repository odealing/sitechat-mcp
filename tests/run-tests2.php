<?php
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
$s = scmcp_default_settings(); $s['read_only'] = true; $s['secret_enabled'] = true; $s['secret_key'] = str_repeat('Ab3', 16); $s['secret_user'] = 7;
update_option('scmcp_settings', $s); update_option('scmcp_db_version', SCMCP_VERSION);
do_action('plugins_loaded'); do_action('rest_api_init');
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n $i\n"; } }
function call($body, $key) { $_SERVER['HTTP_AUTHORIZATION'] = ''; $r = new WP_REST_Request('POST', '/mcp'); $r->body = json_encode($body); $r->params['key'] = $key; return $r; }
echo "Secret URL\n";
check('wrong secret → 404 (no hint it exists)', scmcp_handle(call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], str_repeat('x', 48)))->status === 404);
$r = scmcp_handle(call(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $s['secret_key']));
check('right secret works', $r->status === 200);
check('runs as the chosen user', get_current_user_id() === 7);
echo "Read-only mode\n";
$tools = json_decode(json_encode($r->data), true)['result']['tools'];
check('only read tools listed (' . count($tools) . ')', count($tools) > 15 && !array_filter($tools, function ($t) { return !$t['annotations']['readOnlyHint']; }));
$c = json_decode(json_encode(scmcp_handle(call(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'maintenance_mode', 'arguments' => ['on' => true, 'confirm' => true]]], $s['secret_key']))->data), true)['result'];
check('write tool refused in read-only mode', $c['isError'] && strpos($c['content'][0]['text'], 'read-only') !== false, $c['content'][0]['text']);
echo "Instructions\n";
$i = json_decode(json_encode(scmcp_handle(call(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']], $s['secret_key']))->data), true)['result'];
check('newest protocol accepted', $i['protocolVersion'] === '2025-11-25');
check('server tells the AI it is read-only', strpos($i['instructions'], 'READ-ONLY') !== false);
echo "\nRESULT: $pass passed, $fail failed\n";
