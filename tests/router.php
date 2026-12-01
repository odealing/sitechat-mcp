<?php
// Tiny HTTP front for the stubbed WordPress: every request boots fresh, with one known key.
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
update_option('scmcp_settings', scmcp_default_settings()); update_option('scmcp_db_version', SCMCP_VERSION);
do_action('plugins_loaded'); do_action('rest_api_init');
$KEY = getenv('TESTKEY');
$GLOBALS['wpdb']->insert('wp_scmcp_clients', ['client_id' => 'key_test', 'client_secret_hash' => '', 'name' => 'Hub test', 'redirect_uris' => '', 'created' => 'x']);
$GLOBALS['wpdb']->insert('wp_scmcp_tokens', ['token_hash' => hash('sha256', $KEY), 'type' => 'apikey', 'client_id' => 'key_test', 'user_id' => 1, 'expires' => 4102444800, 'created' => 'x']);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$r = new WP_REST_Request($_SERVER['REQUEST_METHOD'], '/mcp'); $r->body = file_get_contents('php://input');
if (preg_match('#/mcp/([A-Za-z0-9]+)$#', $path, $m)) $r->params['key'] = $m[1];
$res = scmcp_handle($r);
http_response_code($res->status);
header('Content-Type: application/json');
echo $res->data === null ? '' : json_encode($res->data);
