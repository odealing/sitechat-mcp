<?php
if (!defined('ABSPATH')) exit;

/**
 * Client for Kestrel API Manager for WooCommerce (tested API: 3.9.x), endpoint "<store>/?wc-api=wc-am-api".
 *
 * Uses only documented actions and parameters (woocommerce.com/document/api-documentation/):
 *   activate, deactivate, status, product_list, information, update  — with api_key, product_id, instance, object, version, plugin_name, slug.
 * Protocol-compatible with the official PHP library (github.com/kestrelcommerce/wc-api-manager-php-library v2.12.2), hardened:
 *   - TLS certificate verification is never turned off (the library disables it on "staging-looking" hosts)
 *   - parameters are sent in the POST body so the license key stays out of URLs and server access logs;
 *     only if the server ignores the body does it fall back to the library's query-string style (remembered per site)
 *   - plugin details use the JSON "information" action, never the deprecated serialized "plugininformation" (no unserialize of remote data)
 */
class SCMCP_License_Client {
  const TIMEOUT = 15;

  public static function api_url() {
    $base = apply_filters('scmcp_license_api_url', defined('SCMCP_LICENSE_API_URL') ? SCMCP_LICENSE_API_URL : 'https://odealing.com/');
    if (stripos($base, 'https://') !== 0) $base = 'https://odealing.com/'; // license traffic is HTTPS only
    return add_query_arg('wc-api', 'wc-am-api', trailingslashit($base));
  }

  /** Site identifier sent as "object": the home URL without scheme (as the official library does). */
  public static function object_domain() { return untrailingslashit(str_ireplace(['http://', 'https://'], '', home_url())); }

  /**
   * Call one API action. Returns:
   *   ['ok' => true,  'body' => array]                           — server answered with JSON (success true OR false)
   *   ['ok' => false, 'kind' => 'network'|'http'|'invalid', 'message' => string, 'http' => int]  — no usable answer
   * The license key is never included in returned messages.
   */
  public static function request($action, array $params) {
    $params = ['wc_am_action' => $action] + array_filter($params, function ($v) { return $v !== null && $v !== ''; });
    $mode = get_option('scmcp_license_transport', 'body');
    $r = self::send($params, $mode);
    // A server that ignored the POST body answers like a request without parameters; retry once the documented query way.
    if ($mode === 'body' && $r['ok'] && self::looks_like_missing_params($r['body'])) {
      $q = self::send($params, 'query');
      if ($q['ok'] && !self::looks_like_missing_params($q['body'])) { update_option('scmcp_license_transport', 'query', false); return $q; }
    }
    return $r;
  }

  private static function send(array $params, $mode) {
    $args = [
      'timeout' => self::TIMEOUT,
      'redirection' => 2,
      'sslverify' => true,
      'user-agent' => 'SiteChat-MCP/' . SCMCP_VERSION . '; ' . home_url('/'),
      'headers' => ['Accept' => 'application/json'],
    ];
    $url = self::api_url();
    if ($mode === 'query') $url .= '&' . http_build_query($params);
    else $args['body'] = $params;
    $res = wp_safe_remote_post($url, apply_filters('scmcp_license_http_args', $args, $params['wc_am_action']));
    if (is_wp_error($res)) return ['ok' => false, 'kind' => 'network', 'message' => self::scrub($res->get_error_message())];
    $code = (int)wp_remote_retrieve_response_code($res);
    $raw = (string)wp_remote_retrieve_body($res);
    if ($code !== 200) return ['ok' => false, 'kind' => 'http', 'http' => $code, 'message' => 'The license server answered HTTP ' . $code . '.'];
    $json = json_decode($raw, true);
    if (!is_array($json)) return ['ok' => false, 'kind' => 'invalid', 'http' => $code, 'message' => 'The license server answered with something that is not JSON (a firewall, maintenance page or cache may be in the way).'];
    return ['ok' => true, 'body' => $json, 'http' => $code];
  }

  /** Heuristic for "the server didn't see our parameters": an error that names a missing key/action. */
  private static function looks_like_missing_params(array $b) {
    if (!empty($b['success'])) return false;
    $e = strtolower((string)($b['error'] ?? $b['data']['error'] ?? ''));
    return $e !== '' && (strpos($e, 'missing') !== false || strpos($e, 'wc_am_action') !== false || strpos($e, 'invalid request') !== false || strpos($e, 'required') !== false);
  }

  /** Never let a key leak into messages or logs. */
  public static function scrub($s) { return preg_replace('/(api_key=)[^&\s]+/i', '$1•••', (string)$s); }

  /** Error text from an API error response. */
  public static function error_text(array $b) {
    $m = $b['error'] ?? $b['data']['error'] ?? $b['message'] ?? 'The license server refused the request.';
    return self::scrub(wp_strip_all_tags((string)$m));
  }

  /* ---------------- documented actions ---------------- */

  public static function activate($key, $product_id, $instance) {
    return self::request('activate', ['api_key' => $key, 'product_id' => (int)$product_id, 'instance' => $instance, 'object' => self::object_domain(), 'version' => SCMCP_VERSION]);
  }
  public static function deactivate($key, $product_id, $instance) {
    return self::request('deactivate', ['api_key' => $key, 'product_id' => (int)$product_id, 'instance' => $instance]);
  }
  public static function status($key, $product_id, $instance) {
    return self::request('status', ['api_key' => $key, 'product_id' => (int)$product_id, 'instance' => $instance, 'version' => SCMCP_VERSION]);
  }
  public static function product_list($key, $instance) {
    return self::request('product_list', ['api_key' => $key, 'instance' => $instance]);
  }
  /** Authenticated when $key is given; otherwise only product_id + plugin_name (no download package). */
  public static function information($key, $product_id, $instance) {
    $p = ['product_id' => (int)$product_id, 'plugin_name' => plugin_basename(SCMCP_FILE)];
    if ($key) $p += ['api_key' => $key, 'instance' => $instance, 'version' => SCMCP_VERSION];
    return self::request('information', $p);
  }
  public static function update($key, $product_id, $instance) {
    $p = ['product_id' => (int)$product_id, 'plugin_name' => plugin_basename(SCMCP_FILE)];
    if ($key) $p += ['api_key' => $key, 'instance' => $instance, 'version' => SCMCP_VERSION, 'slug' => 'sitechat-mcp'];
    return self::request('update', $p);
  }
}
