<?php
if (!defined('ABSPATH')) exit;

/**
 * Small built-in features the AI can switch on, so they work even without extra plugins:
 *  - Maintenance mode (503 page for visitors; logged-in admins still see the site)
 *  - Simple redirects (used when no redirect plugin such as Redirection / Rank Math / Yoast Premium is active)
 */

add_action('template_redirect', function () {
  $m = get_option('scmcp_maintenance');
  if (empty($m['on']) || current_user_can('edit_posts') || is_admin()) return;
  if (defined('REST_REQUEST') || (isset($_GET['scmcp_oauth']))) return;
  status_header(503);
  header('Retry-After: 3600');
  nocache_headers();
  $title = $m['title'] ?? __('We\'ll be back soon', 'sitechat-mcp');
  $msg = $m['message'] ?? __('We\'re doing some scheduled maintenance. Please check back shortly.', 'sitechat-mcp');
  echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html($title) . '</title>'
    . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:17px/1.6 -apple-system,Segoe UI,Roboto,sans-serif;background:#0f172a;color:#e2e8f0;text-align:center;padding:20px}h1{font-size:32px;margin:0 0 10px;color:#fff}</style></head>'
    . '<body><div><h1>' . esc_html($title) . '</h1><p>' . esc_html($msg) . '</p></div></body></html>';
  exit;
}, 0);

add_action('template_redirect', function () {
  $rules = get_option('scmcp_redirects', []);
  if (!$rules || !is_array($rules)) return;
  $path = '/' . ltrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
  foreach ($rules as $r) {
    $from = '/' . ltrim($r['from'], '/');
    if (untrailingslashit($from) === untrailingslashit($path) || ($from !== '/' && rtrim($from, '/') === rtrim($path, '/'))) {
      wp_redirect($r['to'], (int)($r['code'] ?? 301), 'SiteChat MCP');
      exit;
    }
  }
}, 1);
