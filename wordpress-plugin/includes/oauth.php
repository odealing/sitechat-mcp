<?php
if (!defined('ABSPATH')) exit;

/**
 * OAuth 2.1 authorization server for MCP clients (ChatGPT, Claude, Claude Code, MCP Inspector…).
 *  - Protected resource metadata (RFC 9728) and authorization server metadata (RFC 8414)
 *  - Dynamic client registration (RFC 7591)
 *  - Authorization code + PKCE (S256 only), consent screen with your normal WordPress login
 *  - Refresh tokens with rotation, revocation
 * Access tokens last 1 hour, refresh tokens 60 days. Only users with the "approve" capability
 * (default: Administrators) can approve a connection.
 */

const SCMCP_ACCESS_TTL = 3600;
const SCMCP_REFRESH_TTL = 5184000; // 60 days

function scmcp_issuer() { return untrailingslashit(home_url()); }
function scmcp_prm_url() { return rest_url(SCMCP_NS . '/oauth/protected-resource'); }
function scmcp_authorize_url() { return add_query_arg('scmcp_oauth', 'authorize', home_url('/')); }

function scmcp_as_metadata() {
  return [
    'issuer' => scmcp_issuer(),
    'authorization_endpoint' => scmcp_authorize_url(),
    'token_endpoint' => rest_url(SCMCP_NS . '/oauth/token'),
    'registration_endpoint' => rest_url(SCMCP_NS . '/oauth/register'),
    'revocation_endpoint' => rest_url(SCMCP_NS . '/oauth/revoke'),
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
    'scopes_supported' => ['wordpress'],
    'service_documentation' => admin_url('options-general.php?page=sitechat-mcp'),
  ];
}
function scmcp_prm_metadata() {
  return [
    'resource' => scmcp_mcp_url(),
    'authorization_servers' => [scmcp_issuer()],
    'scopes_supported' => ['wordpress'],
    'bearer_methods_supported' => ['header'],
    'resource_name' => get_bloginfo('name') . ' WordPress (SiteChat MCP)',
  ];
}

// ── /.well-known/* discovery at the site root (any path suffix clients may append) ──
add_action('plugins_loaded', function () {
  $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
  $home = rtrim((string)parse_url(home_url(), PHP_URL_PATH), '/');
  if ($home && strpos($path, $home) === 0) $path = substr($path, strlen($home));
  if (strpos($path, '/.well-known/') !== 0) return;
  if (!scmcp_setting('enabled')) return;
  if (preg_match('#^/\.well-known/oauth-protected-resource#', $path)) scmcp_json_exit(scmcp_prm_metadata());
  if (preg_match('#^/\.well-known/(oauth-authorization-server|openid-configuration)#', $path)) scmcp_json_exit(scmcp_as_metadata());
}, 0);

function scmcp_json_exit($data, $code = 200) {
  status_header($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Access-Control-Allow-Origin: *');
  header('Cache-Control: no-store');
  echo wp_json_encode($data, JSON_UNESCAPED_SLASHES);
  exit;
}

add_action('rest_api_init', function () {
  register_rest_route(SCMCP_NS, '/oauth/protected-resource', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () { return scmcp_prm_metadata(); }]);
  register_rest_route(SCMCP_NS, '/oauth/metadata', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () { return scmcp_as_metadata(); }]);
  register_rest_route(SCMCP_NS, '/oauth/register', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'scmcp_oauth_register']);
  register_rest_route(SCMCP_NS, '/oauth/token', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'scmcp_oauth_token']);
  register_rest_route(SCMCP_NS, '/oauth/revoke', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'scmcp_oauth_revoke']);
});

function scmcp_oauth_error($err, $desc, $code = 400) {
  $r = new WP_REST_Response(['error' => $err, 'error_description' => $desc], $code);
  $r->header('Cache-Control', 'no-store');
  return $r;
}

/** Only https redirect URIs, or http on localhost/loopback (for desktop tools like Claude Code / MCP Inspector). */
function scmcp_valid_redirect($u) {
  $p = wp_parse_url($u);
  if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) return false;
  if ($p['scheme'] === 'https') return true;
  return $p['scheme'] === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]', '::1'], true);
}

// ── Dynamic client registration ──
function scmcp_oauth_register(WP_REST_Request $req) {
  if (!scmcp_setting('enabled')) return scmcp_oauth_error('access_denied', 'SiteChat MCP is disabled', 403);
  $b = $req->get_json_params() ?: $req->get_body_params();
  $uris = array_values(array_filter((array)($b['redirect_uris'] ?? []), 'is_string'));
  if (!$uris) return scmcp_oauth_error('invalid_redirect_uri', 'redirect_uris is required');
  foreach ($uris as $u) if (!scmcp_valid_redirect($u)) return scmcp_oauth_error('invalid_redirect_uri', 'Redirect URIs must use https (or http://localhost): ' . $u);
  // simple abuse limit: 30 registrations per hour per IP
  $rk = 'scmcp_reg_' . md5(scmcp_ip());
  $n = (int)get_transient($rk);
  if ($n > 30) return scmcp_oauth_error('temporarily_unavailable', 'Too many registrations, try later', 429);
  set_transient($rk, $n + 1, HOUR_IN_SECONDS);

  global $wpdb;
  $id = 'scmcp_' . bin2hex(random_bytes(12));
  $method = in_array($b['token_endpoint_auth_method'] ?? 'none', ['client_secret_post', 'client_secret_basic'], true) ? $b['token_endpoint_auth_method'] : 'none';
  $secret = $method === 'none' ? '' : bin2hex(random_bytes(24));
  $wpdb->insert($wpdb->prefix . 'scmcp_clients', [
    'client_id' => $id, 'client_secret_hash' => $secret ? hash('sha256', $secret) : '',
    'name' => substr(sanitize_text_field($b['client_name'] ?? 'MCP client'), 0, 190),
    'redirect_uris' => wp_json_encode($uris), 'created' => current_time('mysql', true),
  ]);
  $out = ['client_id' => $id, 'client_id_issued_at' => time(), 'redirect_uris' => $uris, 'grant_types' => ['authorization_code', 'refresh_token'],
          'response_types' => ['code'], 'token_endpoint_auth_method' => $method, 'client_name' => $b['client_name'] ?? 'MCP client'];
  if ($secret) { $out['client_secret'] = $secret; $out['client_secret_expires_at'] = 0; }
  return new WP_REST_Response($out, 201);
}

function scmcp_get_client($id) {
  global $wpdb;
  return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}scmcp_clients WHERE client_id=%s", (string)$id));
}

// ── Authorization endpoint + consent screen (uses the normal WordPress login) ──
add_action('template_redirect', function () {
  if (($_GET['scmcp_oauth'] ?? '') !== 'authorize') return;
  nocache_headers();
  if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true); // WP Rocket, W3TC, WP Super Cache…
  do_action('litespeed_control_set_nocache', 'sitechat oauth');
  header('X-Frame-Options: DENY');
  if (!scmcp_setting('enabled')) wp_die(esc_html__('SiteChat MCP is turned off.', 'sitechat-mcp'), '', 403);

  $p = wp_unslash($_REQUEST);
  $client = scmcp_get_client($p['client_id'] ?? '');
  $redirect = (string)($p['redirect_uri'] ?? '');
  if (!$client) wp_die(esc_html__('Unknown application (client_id). Remove the connector in ChatGPT/Claude and add it again.', 'sitechat-mcp'), '', 400);
  $allowed = (array)json_decode($client->redirect_uris, true);
  if (!in_array($redirect, $allowed, true)) wp_die(esc_html__('This redirect address is not registered for the application.', 'sitechat-mcp'), '', 400);

  $back = function ($params) use ($redirect, $p) {
    if (!empty($p['state'])) $params['state'] = $p['state'];
    $params['iss'] = scmcp_issuer();
    wp_redirect(add_query_arg(array_map('rawurlencode', $params), $redirect));
    exit;
  };
  if (($p['response_type'] ?? '') !== 'code') $back(['error' => 'unsupported_response_type']);
  if (empty($p['code_challenge']) || ($p['code_challenge_method'] ?? '') !== 'S256') $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required']);

  if (!is_user_logged_in()) { wp_safe_redirect(wp_login_url(add_query_arg(null, null))); exit; }
  $user = wp_get_current_user();
  if (!user_can($user, scmcp_setting('approve_cap', 'manage_options'))) {
    wp_die(esc_html__('Your WordPress account is not allowed to connect AI assistants. Sign in as an Administrator.', 'sitechat-mcp'), '', 403);
  }

  if (function_exists('scmcp_license_entitled') && !scmcp_license_entitled()) {
    $L = scmcp_license_links();
    wp_die('<h1>' . esc_html__('SiteChat MCP license needed', 'sitechat-mcp') . '</h1><p>' . esc_html__('New AI connections can only be approved while the license is active.', 'sitechat-mcp') . '</p><p>'
      . sprintf('<a href="%s">%s</a> · <a href="%s">%s</a> · <a href="%s">%s</a> · <a href="%s">%s</a>', esc_url($L['shop']), esc_html__('Buy or renew a plan', 'sitechat-mcp'), esc_url($L['account']), esc_html__('My Account', 'sitechat-mcp'), esc_url($L['api_keys']), esc_html__('License keys', 'sitechat-mcp'), esc_url(admin_url('options-general.php?page=sitechat-mcp&tab=license')), esc_html__('Activate license', 'sitechat-mcp')) . '</p>', esc_html__('License needed', 'sitechat-mcp'), ['response' => 403]);
  }
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_admin_referer('scmcp_consent_' . $client->client_id);
    if (empty($_POST['approve'])) $back(['error' => 'access_denied', 'error_description' => 'The user declined access']);
    $code = bin2hex(random_bytes(24));
    set_transient('scmcp_code_' . hash('sha256', $code), [
      'client_id' => $client->client_id, 'user_id' => $user->ID, 'redirect_uri' => $redirect,
      'challenge' => (string)$p['code_challenge'], 'resource' => (string)($p['resource'] ?? ''),
    ], 600);
    $GLOBALS['scmcp_client_name'] = $client->name;
    scmcp_notify('new_app', $client->name . ' was approved by ' . $user->user_login . ' (redirects to ' . wp_parse_url($redirect, PHP_URL_HOST) . ')');
    $back(['code' => $code]);
  }
  scmcp_render_consent($client, $user, $redirect);
  exit;
});

function scmcp_render_consent($client, $user, $redirect) {
  $host = wp_parse_url($redirect, PHP_URL_HOST);
  $known = ['claude.ai' => 'Claude', 'claude.com' => 'Claude', 'chatgpt.com' => 'ChatGPT', 'chat.openai.com' => 'ChatGPT', 'openai.com' => 'ChatGPT', 'localhost' => 'a desktop app on this computer', '127.0.0.1' => 'a desktop app on this computer'];
  $who = $client->name;
  foreach ($known as $h => $n) if ($host === $h || substr($host, -strlen('.' . $h)) === '.' . $h) { $who = $n . ($client->name && stripos($client->name, $n) === false ? ' (' . $client->name . ')' : ''); break; }
  $ro = scmcp_setting('read_only');
  ?><!DOCTYPE html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title><?php esc_html_e('Connect AI assistant', 'sitechat-mcp'); ?></title>
  <style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f0f2f5;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1e1e1e}
  .b{background:#fff;max-width:460px;width:92vw;border-radius:16px;box-shadow:0 20px 50px -20px rgba(0,0,0,.25);padding:30px}
  h1{font-size:21px;margin:0 0 6px}.s{color:#50575e;margin:0 0 18px}.who{font-weight:700}
  ul{margin:0 0 18px;padding-left:20px;color:#3c434a}li{margin:4px 0}.w{background:#fcf9e8;border-left:4px solid #dba617;padding:10px 12px;border-radius:6px;font-size:13.5px;margin-bottom:18px}
  .r{display:flex;gap:10px}button{flex:1;padding:12px;border-radius:10px;font-size:15px;font-weight:600;cursor:pointer;border:1px solid #c3c4c7;background:#fff}
  button.ok{background:#2271b1;border-color:#2271b1;color:#fff}.f{font-size:12.5px;color:#787c82;margin-top:14px}</style></head><body>
  <form class="b" method="post">
    <?php wp_nonce_field('scmcp_consent_' . $client->client_id); ?>
    <h1><?php printf(esc_html__('Connect %s to %s?', 'sitechat-mcp'), '<span class="who">' . esc_html($who) . '</span>', esc_html(get_bloginfo('name'))); ?></h1>
    <p class="s"><?php printf(esc_html__('Signed in as %s. It will act with your permissions:', 'sitechat-mcp'), '<b>' . esc_html($user->display_name) . '</b>'); ?></p>
    <ul>
      <?php if ($ro): ?><li><?php esc_html_e('Read your content, settings, plugins and stats (read-only mode is on)', 'sitechat-mcp'); ?></li>
      <?php else: ?>
      <li><?php esc_html_e('Create, edit and delete posts, pages and media', 'sitechat-mcp'); ?></li>
      <li><?php esc_html_e('Manage plugins, themes, SEO, cache and settings', 'sitechat-mcp'); ?></li>
      <li><?php esc_html_e('Use any feature of your site that has a REST API', 'sitechat-mcp'); ?></li>
      <?php endif; ?>
    </ul>
    <div class="w"><?php printf(esc_html__('Only approve if you just started this connection yourself. Access will be sent to %s. You can revoke it anytime in Settings → SiteChat MCP.', 'sitechat-mcp'), '<b>' . esc_html($host) . '</b>'); ?></div>
    <div class="r"><button type="submit" name="deny" value="1"><?php esc_html_e('Cancel', 'sitechat-mcp'); ?></button><button type="submit" class="ok" name="approve" value="1"><?php esc_html_e('Approve', 'sitechat-mcp'); ?></button></div>
    <p class="f"><?php esc_html_e('Every action is recorded in the SiteChat MCP activity log.', 'sitechat-mcp'); ?></p>
  </form></body></html><?php
}

// ── Token endpoint ──
function scmcp_client_auth(WP_REST_Request $req, $p) {
  $id = $p['client_id'] ?? ''; $secret = $p['client_secret'] ?? '';
  $basic = $req->get_header('authorization');
  if ($basic && stripos($basic, 'Basic ') === 0) {
    $dec = base64_decode(substr($basic, 6));
    if ($dec && strpos($dec, ':') !== false) { [$id, $secret] = array_map('rawurldecode', explode(':', $dec, 2)); }
  }
  $c = scmcp_get_client($id);
  if (!$c) return null;
  if ($c->client_secret_hash !== '' && !hash_equals($c->client_secret_hash, hash('sha256', (string)$secret))) return null;
  return $c;
}

function scmcp_issue_tokens($client_id, $user_id) {
  global $wpdb;
  $access = bin2hex(random_bytes(32)); $refresh = bin2hex(random_bytes(32)); $now = current_time('mysql', true);
  $wpdb->insert($wpdb->prefix . 'scmcp_tokens', ['token_hash' => hash('sha256', $access), 'type' => 'access', 'client_id' => $client_id, 'user_id' => $user_id, 'expires' => time() + SCMCP_ACCESS_TTL, 'created' => $now]);
  $wpdb->insert($wpdb->prefix . 'scmcp_tokens', ['token_hash' => hash('sha256', $refresh), 'type' => 'refresh', 'client_id' => $client_id, 'user_id' => $user_id, 'expires' => time() + SCMCP_REFRESH_TTL, 'created' => $now]);
  $r = new WP_REST_Response(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => SCMCP_ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => 'wordpress'], 200);
  $r->header('Cache-Control', 'no-store'); $r->header('Pragma', 'no-cache');
  return $r;
}

function scmcp_oauth_token(WP_REST_Request $req) {
  $p = $req->get_body_params() ?: ($req->get_json_params() ?: []);
  $client = scmcp_client_auth($req, $p);
  if (!$client) return scmcp_oauth_error('invalid_client', 'Unknown client or wrong secret', 401);
  $grant = $p['grant_type'] ?? '';
  global $wpdb;

  if ($grant === 'authorization_code') {
    $key = 'scmcp_code_' . hash('sha256', (string)($p['code'] ?? ''));
    $data = get_transient($key);
    delete_transient($key); // single use
    if (!$data || $data['client_id'] !== $client->client_id) return scmcp_oauth_error('invalid_grant', 'Code is invalid or expired');
    if (($p['redirect_uri'] ?? $data['redirect_uri']) !== $data['redirect_uri']) return scmcp_oauth_error('invalid_grant', 'redirect_uri mismatch');
    $verifier = (string)($p['code_verifier'] ?? '');
    $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    if ($verifier === '' || !hash_equals($data['challenge'], $calc)) return scmcp_oauth_error('invalid_grant', 'PKCE verification failed');
    return scmcp_issue_tokens($client->client_id, (int)$data['user_id']);
  }

  if ($grant === 'refresh_token') {
    $row = scmcp_find_token((string)($p['refresh_token'] ?? ''), 'refresh');
    if (!$row || $row->client_id !== $client->client_id) return scmcp_oauth_error('invalid_grant', 'Refresh token is invalid, expired or revoked');
    $wpdb->update($wpdb->prefix . 'scmcp_tokens', ['revoked' => 1], ['id' => $row->id]); // rotate
    $u = get_userdata($row->user_id);
    if (!$u || !user_can($u, scmcp_setting('approve_cap', 'manage_options'))) return scmcp_oauth_error('invalid_grant', 'User no longer has access');
    return scmcp_issue_tokens($client->client_id, (int)$row->user_id);
  }
  return scmcp_oauth_error('unsupported_grant_type', 'Use authorization_code or refresh_token');
}

function scmcp_oauth_revoke(WP_REST_Request $req) {
  $p = $req->get_body_params() ?: ($req->get_json_params() ?: []);
  global $wpdb;
  $t = (string)($p['token'] ?? '');
  if ($t !== '') $wpdb->update($wpdb->prefix . 'scmcp_tokens', ['revoked' => 1], ['token_hash' => hash('sha256', $t)]);
  return new WP_REST_Response(null, 200);
}

/** Revoke every token for a client (used by the settings page). */
function scmcp_revoke_client($client_id, $user_id = 0) {
  global $wpdb;
  $w = ['client_id' => $client_id];
  if ($user_id) $w['user_id'] = $user_id;
  $wpdb->update($wpdb->prefix . 'scmcp_tokens', ['revoked' => 1], $w);
}
