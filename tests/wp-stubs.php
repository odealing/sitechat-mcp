<?php
// Minimal WordPress stand-in for testing SiteChat MCP's protocol, auth and registry layers.
error_reporting(E_ALL);
define('ABSPATH', __DIR__ . '/wproot/');
define('DAY_IN_SECONDS', 86400); define('HOUR_IN_SECONDS', 3600); define('MB_IN_BYTES', 1048576);
define('ARRAY_A', 'ARRAY_A'); define('OBJECT', 'OBJECT');
$GLOBALS['__hooks'] = []; $GLOBALS['__opts'] = []; $GLOBALS['__trans'] = []; $GLOBALS['__routes'] = [];
$GLOBALS['__user'] = 0; $GLOBALS['__caps'] = ['manage_options' => true, 'edit_posts' => true, 'read' => true];

function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['__hooks'][$h][$p][] = [$cb, $n]; return true; }
function add_filter($h, $cb, $p = 10, $n = 1) { return add_action($h, $cb, $p, $n); }
function has_action($h) { return !empty($GLOBALS['__hooks'][$h]); }
function do_action($h, ...$a) { if (empty($GLOBALS['__hooks'][$h])) return; ksort($GLOBALS['__hooks'][$h]); foreach ($GLOBALS['__hooks'][$h] as $cbs) foreach ($cbs as [$cb, $n]) call_user_func_array($cb, array_slice($a, 0, $n)); }
function apply_filters($h, $v, ...$a) { if (empty($GLOBALS['__hooks'][$h])) return $v; ksort($GLOBALS['__hooks'][$h]); foreach ($GLOBALS['__hooks'][$h] as $cbs) foreach ($cbs as [$cb, $n]) $v = call_user_func_array($cb, array_slice(array_merge([$v], $a), 0, $n)); return $v; }
function register_activation_hook() {} function register_deactivation_hook() {}
function plugin_dir_path($f) { return dirname($f) . '/'; } function plugin_dir_url($f) { return 'https://example.com/wp-content/plugins/sitechat-mcp/'; }
function plugin_basename($f) { return 'sitechat-mcp/sitechat-mcp.php'; }
function is_admin() { return false; }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['__opts'][$k] = $v; do_action('update_option_' . $k); return true; }
function delete_option($k) { unset($GLOBALS['__opts'][$k]); }
function get_transient($k) { $t = $GLOBALS['__trans'][$k] ?? null; return $t && $t[1] > time() ? $t[0] : false; }
function set_transient($k, $v, $e = 600) { $GLOBALS['__trans'][$k] = [$v, time() + $e]; return true; }
function delete_transient($k) { unset($GLOBALS['__trans'][$k]); }
function wp_parse_args($a, $d) { return array_merge($d, (array)$a); }
function wp_next_scheduled() { return true; } function wp_schedule_event() {}
function current_user_can($c) { return getenv('ADMIN') ? true : !empty($GLOBALS['__caps'][$c]); }
function user_can($u, $c) { return getenv('ADMIN') ? true : !empty($GLOBALS['__caps'][$c]); }
function get_current_user_id() { return $GLOBALS['__user']; }
function wp_set_current_user($id) { $GLOBALS['__user'] = $id; }
function wp_get_current_user() { return (object)['ID' => $GLOBALS['__user'], 'user_login' => 'admin', 'display_name' => 'Admin']; }
function get_userdata($id) { return $id ? (object)['ID' => $id, 'user_login' => 'admin'] : false; }
function wp_json_encode($d, $o = 0) { return json_encode($d, $o); }
function home_url($p = '') { return 'https://example.com' . $p; }
function rest_url($p = '') { return 'https://example.com/wp-json/' . ltrim($p, '/'); }
function admin_url($p = '') { return 'https://example.com/wp-admin/' . $p; }
function get_bloginfo($k = '') { return $k === 'name' ? 'Example Site' : ($k === 'version' ? '6.8.3' : ''); }
function untrailingslashit($s) { return rtrim($s, '/\\'); }
function esc_attr($s) { return htmlspecialchars((string)$s, ENT_QUOTES); } function esc_html($s) { return esc_attr($s); }
function esc_url_raw($s) { return (string)$s; } function esc_url($s) { return (string)$s; }
function sanitize_text_field($s) { return trim(strip_tags((string)$s)); } function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$s)); }
function wp_unslash($v) { return stripslashes_deep($v); } function wp_slash($v) { return is_array($v) ? array_map("wp_slash", $v) : (is_string($v) ? addslashes($v) : $v); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function current_time($t, $gmt = 0) { return gmdate('Y-m-d H:i:s'); }
function is_wp_error($x) { return $x instanceof WP_Error; }
class WP_Error { public $m; function __construct($c = '', $m = '') { $this->m = $m; } function get_error_message() { return $this->m; } }
function status_header($c) { $GLOBALS['__status'] = $c; }
 function wp_cache_flush() {} function clean_post_cache() {}
function add_query_arg($a, $b = null) { return $b . '?' . http_build_query((array)$a); }
function register_rest_route($ns, $route, $args) { $GLOBALS['__routes']['/' . $ns . $route] = $args; }
function rest_get_server() { return null; }
function wp_trim_words($s, $n = 55) { return implode(' ', array_slice(explode(' ', $s), 0, $n)); }
function wp_strip_all_tags($s) { return strip_tags((string)$s); }
function __($s) { return $s; } function esc_html__($s) { return $s; }

class WP_REST_Request {
  public $method, $route, $params = [], $body = '', $headers = [];
  function __construct($m = 'GET', $r = '') { $this->method = $m; $this->route = $r; }
  function get_param($k) { return $this->params[$k] ?? null; }
  function get_method() { return $this->method; }
  function get_body() { return $this->body; }
  function get_header($k) { return $this->headers[strtolower($k)] ?? null; }
  function get_json_params() { return json_decode($this->body, true); }
  function get_body_params() { $o = []; parse_str($this->body, $o); return ($this->headers['content-type'] ?? '') === 'application/x-www-form-urlencoded' ? $o : []; }
}
class WP_REST_Response {
  public $data, $status, $headers = [];
  function __construct($d = null, $s = 200) { $this->data = $d; $this->status = $s; }
  function header($k, $v) { $this->headers[$k] = $v; }
  function get_status() { return $this->status; } function get_headers() { return $this->headers; }
}

/** wpdb on SQLite (enough for the plugin's own tables) */
class wpdb_sqlite {
  public $prefix = 'wp_', $options = 'wp_options', $last_error = ''; private $pdo;
  function __construct() {
    $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $this->pdo->exec("CREATE TABLE wp_scmcp_clients (client_id TEXT PRIMARY KEY, client_secret_hash TEXT DEFAULT '', name TEXT, redirect_uris TEXT, meta TEXT, created TEXT);
      CREATE TABLE wp_scmcp_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT UNIQUE, type TEXT, client_id TEXT, user_id INTEGER, expires INTEGER, created TEXT, last_used TEXT, revoked INTEGER DEFAULT 0);
      CREATE TABLE wp_scmcp_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT, user_id INTEGER, client TEXT, client_id TEXT DEFAULT '', session TEXT DEFAULT '', kind TEXT DEFAULT '', status TEXT DEFAULT 'ok', tool TEXT, args TEXT, ok INTEGER, message TEXT, ip TEXT, ms INTEGER);");
  }
  function prepare($q, ...$a) { if (count($a) === 1 && is_array($a[0])) $a = $a[0]; $i = 0; return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $a) { $v = $a[$i++]; return $m[0] === '%d' ? (int)$v : $this->pdo->quote((string)$v); }, $q); }
  function insert($t, $d) { $k = array_keys($d); $st = $this->pdo->prepare("INSERT INTO $t (" . implode(',', $k) . ') VALUES (' . implode(',', array_fill(0, count($k), '?')) . ')'); return $st->execute(array_values($d)); }
  function update($t, $d, $w) { $set = implode(',', array_map(function ($k) { return "$k=?"; }, array_keys($d))); $wh = implode(' AND ', array_map(function ($k) { return "$k=?"; }, array_keys($w))); $st = $this->pdo->prepare("UPDATE $t SET $set WHERE $wh"); return $st->execute(array_merge(array_values($d), array_values($w))); }
  function get_row($q) { $r = $this->pdo->query($q)->fetch(PDO::FETCH_OBJ); return $r ?: null; }
  public $posts = 'wp_posts', $postmeta = 'wp_postmeta';
  function get_col($q) { return $this->pdo->query($q)->fetchAll(PDO::FETCH_COLUMN); }
  function get_var($q) { $r = $this->pdo->query($q)->fetchColumn(); return $r === false ? null : $r; }
  function get_results($q, $o = OBJECT) { return $this->pdo->query($q)->fetchAll($o === ARRAY_A ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ); }
  function query($q) { return $this->pdo->exec($q); }
  function esc_like($s) { return $s; } // SQLite LIKE has no backslash escape
}
$GLOBALS['wpdb'] = new wpdb_sqlite();

if (!function_exists('wp_generate_password')) { function wp_generate_password($n = 12, $s = true, $x = false) { $c = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'; $o = ''; for ($i = 0; $i < $n; $i++) $o .= $c[random_int(0, 61)]; return $o; } }
if (!function_exists('wp_parse_url')) { function wp_parse_url($u, $c = -1) { return parse_url($u, $c); } }
if (!function_exists('untrailingslashit')) { function untrailingslashit($s) { return rtrim($s, '/\\'); } }
if (!function_exists('get_transient')) { function get_transient($k) { return get_option('_t_' . $k); } }
if (!function_exists('delete_transient')) { function delete_transient($k) { return delete_option('_t_' . $k); } }
require __DIR__ . '/wp-posts.php';
