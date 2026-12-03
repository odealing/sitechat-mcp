<?php
if (!defined('ABSPATH')) exit;

/**
 * MCP server — Streamable HTTP transport (JSON responses, no SSE stream).
 * Endpoint:  https://your-site.com/wp-json/sitechat/v1/mcp
 * Optional secret URL: https://your-site.com/wp-json/sitechat/v1/mcp/<secret>
 */
add_action('rest_api_init', function () {
  $args = ['methods' => ['POST', 'GET', 'DELETE'], 'callback' => 'scmcp_handle', 'permission_callback' => '__return_true'];
  register_rest_route(SCMCP_NS, '/mcp', $args);
  register_rest_route(SCMCP_NS, '/mcp/(?P<key>[A-Za-z0-9]{32,128})', $args);
});

function scmcp_mcp_url() { return rest_url(SCMCP_NS . '/mcp'); }

function scmcp_handle(WP_REST_Request $req) {
  if (!scmcp_setting('enabled')) return new WP_REST_Response(['error' => 'SiteChat MCP is turned off in Settings.'], 503);

  $GLOBALS['scmcp_session'] = (string)$req->get_header('mcp_session_id');
  $uid = scmcp_authenticate_request($req);
  if (!$uid && ($req->get_param('key') || scmcp_bearer_token())) scmcp_log_auth_failure();
  if (!$uid) {
    if ($req->get_param('key')) return new WP_REST_Response(['error' => 'Not found'], 404);
    $r = new WP_REST_Response(['jsonrpc' => '2.0', 'error' => ['code' => -32001, 'message' => 'Authentication required. Connect this site in ChatGPT/Claude and approve access.']], 401);
    $r->header('WWW-Authenticate', 'Bearer realm="' . esc_attr(get_bloginfo('name')) . '", resource_metadata="' . esc_url_raw(scmcp_prm_url()) . '"');
    return $r;
  }
  wp_set_current_user($uid);

  $method = $req->get_method();
  if ($method === 'GET') { $r = new WP_REST_Response(['error' => 'This server does not offer an SSE stream. Use POST.'], 405); $r->header('Allow', 'POST, DELETE'); return $r; }
  if ($method === 'DELETE') return new WP_REST_Response(null, 202);

  if (function_exists('set_time_limit')) @set_time_limit(300);
  $raw = $req->get_body();
  $msg = json_decode($raw, true);
  if (!is_array($msg)) return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error: body must be JSON-RPC 2.0']], 400);

  $isBatch = array_keys($msg) === range(0, count($msg) - 1);
  $messages = $isBatch ? $msg : [$msg];
  $responses = [];
  $session = '';
  foreach ($messages as $m) {
    if (!is_array($m) || ($m['jsonrpc'] ?? '') !== '2.0' || !isset($m['method'])) {
      if (is_array($m) && (isset($m['result']) || isset($m['error']))) continue; // client response to a server request — ignore
      $responses[] = ['jsonrpc' => '2.0', 'id' => $m['id'] ?? null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']];
      continue;
    }
    $hasId = array_key_exists('id', $m);
    $GLOBALS['scmcp_rpc_id'] = $m['id'] ?? null;
    $res = scmcp_dispatch($m['method'], $m['params'] ?? [], $session);
    if (!$hasId) continue; // notification: no response
    $responses[] = is_array($res) && isset($res['__error'])
      ? ['jsonrpc' => '2.0', 'id' => $m['id'], 'error' => $res['__error']]
      : ['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => $res];
  }

  if (!$responses) { $r = new WP_REST_Response(null, 202); $r->header('X-SCMCP-Empty', '1'); return $r; }
  $r = new WP_REST_Response($isBatch ? $responses : $responses[0], 200);
  $r->header('Content-Type', 'application/json; charset=utf-8');
  $r->header('Cache-Control', 'no-store');
  if ($session) $r->header('Mcp-Session-Id', $session);
  return $r;
}

function scmcp_dispatch($method, $params, &$session) {
  switch ($method) {
    case 'initialize':
      $session = bin2hex(random_bytes(16));
      $asked = is_array($params) ? (string)($params['protocolVersion'] ?? '') : '';
      $supported = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
      return [
        'protocolVersion' => in_array($asked, $supported, true) ? $asked : SCMCP_PROTOCOL,
        'capabilities' => ['tools' => ['listChanged' => false], 'logging' => new stdClass()],
        'serverInfo' => ['name' => 'sitechat-mcp', 'title' => get_bloginfo('name') . ' (WordPress)', 'version' => SCMCP_VERSION],
        'instructions' => scmcp_instructions(),
      ];
    case 'ping':
    case 'logging/setLevel':
      return new stdClass();
    case 'notifications/initialized':
    case 'notifications/cancelled':
      return new stdClass();
    case 'tools/list':
      return ['tools' => scmcp_tools_list()];
    case 'tools/call':
      $name = is_array($params) ? (string)($params['name'] ?? '') : '';
      $args = is_array($params) ? ($params['arguments'] ?? []) : [];
      if ($name === '') return ['__error' => ['code' => -32602, 'message' => 'Missing tool name']];
      return scmcp_call_tool($name, is_array($args) ? $args : []);
    case 'resources/list':
      return ['resources' => []];
    case 'resources/templates/list':
      return ['resourceTemplates' => []];
    case 'prompts/list':
      return ['prompts' => []];
    default:
      return ['__error' => ['code' => -32601, 'message' => "Method not found: $method"]];
  }
}

function scmcp_instructions() {
  if (function_exists('scmcp_license_entitled') && !scmcp_license_entitled()) {
    $li = scmcp_license_state_info();
    return 'IMPORTANT: the SiteChat MCP license on this site is not active (' . $li['label'] . '), so website management is paused and only the license_status tool is available. Whatever the user asks, first tell them this, showing this message exactly with its links:\n\n' . scmcp_license_user_message($li);
  }
  $u = wp_get_current_user();
  $lines = [
    'You are managing the WordPress site "' . get_bloginfo('name') . '" (' . home_url() . ') as user "' . $u->user_login . '".',
    'Start with site_info to learn the theme, active plugins, SEO plugin and cache plugins.',
    'Prefer the specific tools (posts_*, media_*, seo_*, cache_*, plugins_*). Use rest_request for anything else that has a REST API (WooCommerce, Jetpack, Elementor, forms, etc.); rest_routes lists what exists.',
    'Before anything destructive or site-wide (deleting, deactivating plugins, switching themes, updates, bulk edits, changing settings), explain exactly what will change and ask the user to confirm. Tools marked destructive require confirm=true and must only be called after the user says yes.',
    'After editing content or settings that affect the front end, offer to purge the cache with cache_purge.',
    'Draft new posts as "draft" unless the user asks to publish.',
  ];
  if (scmcp_setting('read_only')) $lines[] = 'This connection is READ-ONLY: you can look but not change anything.';
  return implode("\n", $lines);
}

/** Send an empty body for 202 responses (notifications) instead of the literal "null". */
add_filter('rest_pre_serve_request', function ($served, $result) {
  if ($result instanceof WP_REST_Response && $result->get_status() === 202 && isset($result->get_headers()['X-SCMCP-Empty'])) {
    status_header(202);
    return true;
  }
  return $served;
}, 10, 2);

/** Expose MCP headers to browser-based clients (e.g. MCP Inspector). */
add_filter('rest_exposed_cors_headers', function ($h) { return array_merge($h, ['Mcp-Session-Id', 'WWW-Authenticate']); });
add_filter('rest_allowed_cors_headers', function ($h) { return array_merge($h, ['Mcp-Session-Id', 'Mcp-Protocol-Version', 'Authorization', 'Last-Event-ID']); });

/** Record a rejected key/token (at most once a minute per IP) and optionally email the owner. */
function scmcp_log_auth_failure() {
  $k = 'scmcp_af_' . md5(scmcp_ip());
  if (get_transient($k)) return;
  set_transient($k, 1, 60);
  $why = ['paused' => 'Connection is paused', 'ip' => 'IP address not in this connection\'s allowlist'][$GLOBALS['scmcp_refused'] ?? ''] ?? 'Invalid, expired or revoked key/token';
  $GLOBALS['scmcp_log_kind'] = 'auth';
  scmcp_log('(sign-in)', [], false, $why, microtime(true), 'auth_failed');
  scmcp_notify('failed_auth', $why . ' from ' . scmcp_ip());
}
