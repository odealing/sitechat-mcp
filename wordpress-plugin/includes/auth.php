<?php
if (!defined('ABSPATH')) exit;

/**
 * Authentication for the MCP endpoint. Two ways in:
 *  1. OAuth access token (Authorization: Bearer …) — issued after a WordPress admin approves ChatGPT/Claude.
 *  2. Connection key (Bearer header or /mcp/<key>) — created in Settings → Connection keys.
 *  3. Secret URL (/mcp/<secret>) — optional, off by default, runs as the user chosen in settings.
 * Returns the WP user id or 0.
 */
function scmcp_authenticate_request(WP_REST_Request $req) {
  // Secret URL mode
  $key = (string)$req->get_param('key');
  if ($key !== '') {
    $secret = (string)scmcp_setting('secret_key');
    if (scmcp_setting('secret_enabled') && strlen($secret) >= 32 && hash_equals($secret, $key)) {
      $GLOBALS['scmcp_client_name'] = 'Secret URL';
      $GLOBALS['scmcp_client_id'] = 'secret';
      return (int)scmcp_setting('secret_user');
    }
    return scmcp_auth_key($key); // connection key in the URL (ChatGPT Developer mode)
  }
  $token = scmcp_bearer_token();
  if (!$token) return 0;
  if (strpos($token, SCMCP_KEY_PREFIX) === 0) return scmcp_auth_key($token); // connection key as bearer (Claude plugin, GPT Actions)
  $row = scmcp_find_token($token, 'access');
  if (!$row) return 0;
  global $wpdb;
  $wpdb->update($wpdb->prefix . 'scmcp_tokens', ['last_used' => current_time('mysql', true)], ['id' => $row->id]);
  $name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}scmcp_clients WHERE client_id=%s", $row->client_id));
  $GLOBALS['scmcp_client_name'] = $name ?: $row->client_id;
  // The approving user must still have the required capability
  $u = get_userdata($row->user_id);
  if (!$u || !user_can($u, scmcp_setting('approve_cap', 'manage_options'))) return 0;
  if (!scmcp_client_gate($row->client_id)) return 0;
  return (int)$row->user_id;
}

/** Saved controls of one connection: level, modules, custom_readonly, ips, paused, note. */
function scmcp_client_meta($client_id) {
  global $wpdb;
  $m = json_decode((string)$wpdb->get_var($wpdb->prepare("SELECT meta FROM {$wpdb->prefix}scmcp_clients WHERE client_id=%s", $client_id)), true);
  return (is_array($m) ? $m : []) + ['level' => 'full', 'modules' => [], 'custom_readonly' => false, 'ips' => '', 'paused' => false, 'note' => ''];
}

function scmcp_client_meta_save($client_id, array $m) {
  global $wpdb;
  $wpdb->update($wpdb->prefix . 'scmcp_clients', ['meta' => wp_json_encode($m)], ['client_id' => $client_id]);
}

/** Apply a connection's controls to this request. Returns false when it must be refused (paused / IP not allowed). */
function scmcp_client_gate($client_id) {
  $m = scmcp_client_meta($client_id);
  $GLOBALS['scmcp_client_id'] = $client_id;
  if (!empty($m['paused'])) { $GLOBALS['scmcp_refused'] = 'paused'; return false; }
  if (trim((string)$m['ips']) !== '' && !scmcp_ip_allowed(scmcp_ip(), $m['ips'])) { $GLOBALS['scmcp_refused'] = 'ip'; return false; }
  $GLOBALS['scmcp_scope'] = $m;
  return true;
}

/** "1.2.3.4, 10.0.0.0/8, 2001:db8::/32, 192.168.1.*" */
function scmcp_ip_allowed($ip, $list) {
  foreach (preg_split('/[\s,]+/', (string)$list, -1, PREG_SPLIT_NO_EMPTY) as $rule) {
    if ($rule === $ip) return true;
    if (strpos($rule, '*') !== false && fnmatch($rule, $ip)) return true;
    if (strpos($rule, '/') !== false) {
      [$net, $bits] = explode('/', $rule, 2);
      $a = @inet_pton($ip); $b = @inet_pton($net);
      if ($a === false || $b === false || strlen($a) !== strlen($b)) continue;
      $bits = (int)$bits; $bytes = intdiv($bits, 8); $rem = $bits % 8;
      if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) continue;
      if ($rem === 0 || ((ord($a[$bytes]) ^ ord($b[$bytes])) & (0xFF << (8 - $rem)) & 0xFF) === 0) return true;
    }
  }
  return false;
}

function scmcp_bearer_token() {
  $h = '';
  foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) if (!empty($_SERVER[$k])) { $h = $_SERVER[$k]; break; }
  if (!$h && function_exists('getallheaders')) {
    foreach ((array)getallheaders() as $k => $v) if (strtolower($k) === 'authorization') { $h = $v; break; }
  }
  return preg_match('/^Bearer\s+([A-Za-z0-9._~\-]+)$/i', trim($h), $m) ? $m[1] : '';
}

function scmcp_find_token($token, $type) {
  global $wpdb;
  $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}scmcp_tokens WHERE token_hash=%s AND type=%s AND revoked=0", hash('sha256', $token), $type));
  if (!$row || (int)$row->expires < time()) return null;
  return $row;
}

/**
 * Let WordPress itself treat a valid MCP bearer token as a logged-in user on our routes,
 * so security plugins that block anonymous REST API access don't block ChatGPT/Claude.
 */
add_filter('determine_current_user', function ($uid) {
  if ($uid) return $uid;
  $uri = $_SERVER['REQUEST_URI'] ?? '';
  if (strpos($uri, 'sitechat/v1') === false && strpos($uri, 'sitechat%2Fv1') === false) return $uid;
  $t = scmcp_bearer_token();
  if (!$t) return $uid;
  $row = scmcp_find_token($t, strpos($t, SCMCP_KEY_PREFIX) === 0 ? 'apikey' : 'access');
  return $row ? (int)$row->user_id : $uid;
}, 30);

/** Tell the REST API not to apply cookie/nonce rules or "disable REST" blocks to our MCP route once we've authenticated. */
add_filter('rest_authentication_errors', function ($result) {
  $uri = $_SERVER['REQUEST_URI'] ?? '';
  if (strpos($uri, 'sitechat/v1') !== false || strpos($uri, 'sitechat%2Fv1') !== false) return null;
  return $result;
}, 999);
