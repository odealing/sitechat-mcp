<?php
// A connected user who loses admin rights must lose access immediately
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
update_option('scmcp_settings', scmcp_default_settings()); update_option('scmcp_db_version', SCMCP_VERSION);
$GLOBALS['wpdb']->insert('wp_scmcp_tokens', ['token_hash' => hash('sha256', 'tok123'), 'type' => 'access', 'client_id' => 'c', 'user_id' => 5, 'expires' => time() + 600, 'created' => 'x']);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok123';
$r = new WP_REST_Request('POST', '/mcp'); $r->body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
$GLOBALS['__caps'] = ['read' => true]; // no manage_options any more
echo scmcp_handle($r)->status === 401 ? "  ✓ demoted user is locked out\n" : "  ✗ demoted user still has access\n";
$GLOBALS['wpdb']->insert('wp_scmcp_tokens', ['token_hash' => hash('sha256', 'old'), 'type' => 'access', 'client_id' => 'c', 'user_id' => 1, 'expires' => time() - 5, 'created' => 'x']);
$GLOBALS['__caps'] = ['manage_options' => true, 'read' => true];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer old';
echo scmcp_handle($r)->status === 401 ? "  ✓ expired token rejected\n" : "  ✗ expired token accepted\n";
