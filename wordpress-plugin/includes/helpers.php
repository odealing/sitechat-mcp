<?php
if (!defined('ABSPATH')) exit;

function scmcp_settings() {
  if (!isset($GLOBALS['scmcp_settings_cache'])) $GLOBALS['scmcp_settings_cache'] = wp_parse_args((array)get_option('scmcp_settings', []), scmcp_default_settings());
  return $GLOBALS['scmcp_settings_cache'];
}
// Saved settings apply immediately, even later in the same request
add_action('update_option_scmcp_settings', function () { unset($GLOBALS['scmcp_settings_cache']); });
add_action('add_option_scmcp_settings', function () { unset($GLOBALS['scmcp_settings_cache']); });
function scmcp_setting($k, $d = null) { $s = scmcp_settings(); return array_key_exists($k, $s) ? $s[$k] : $d; }

/** Error returned by a tool. The message is shown to the AI, so make it actionable. */
class SCMCP_Error extends Exception {}
function scmcp_fail($msg) { throw new SCMCP_Error($msg); }
function scmcp_wp($r) { if (is_wp_error($r)) scmcp_fail($r->get_error_message()); return $r; }

function scmcp_ip() {
  foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $h) if (!empty($_SERVER[$h])) return sanitize_text_field(wp_unslash($_SERVER[$h]));
  return '';
}

/** Read an argument with a default and simple type coercion. */
function scmcp_arg(array $a, $k, $d = null) { return array_key_exists($k, $a) && $a[$k] !== null && $a[$k] !== '' ? $a[$k] : $d; }
function scmcp_int(array $a, $k, $d = 0) { return (int)scmcp_arg($a, $k, $d); }
function scmcp_bool(array $a, $k, $d = false) { $v = scmcp_arg($a, $k, $d); return is_bool($v) ? $v : in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on'], true); }
function scmcp_list($v) { if (is_array($v)) return array_values($v); if ($v === null || $v === '') return []; return array_map('trim', explode(',', (string)$v)); }
function scmcp_per_page(array $a, $def = 20, $max = 100) { return max(1, min($max, scmcp_int($a, 'per_page', $def))); }

function scmcp_admin_includes() {
  require_once ABSPATH . 'wp-admin/includes/file.php';
  require_once ABSPATH . 'wp-admin/includes/misc.php';
  require_once ABSPATH . 'wp-admin/includes/plugin.php';
  require_once ABSPATH . 'wp-admin/includes/theme.php';
  require_once ABSPATH . 'wp-admin/includes/update.php';
  require_once ABSPATH . 'wp-admin/includes/media.php';
  require_once ABSPATH . 'wp-admin/includes/image.php';
  require_once ABSPATH . 'wp-admin/includes/post.php';
  require_once ABSPATH . 'wp-admin/includes/user.php';
  require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

/** Compact post summary used by list tools. */
function scmcp_post_summary($p) {
  $p = get_post($p);
  if (!$p) return null;
  return [
    'id' => $p->ID, 'type' => $p->post_type, 'status' => $p->post_status, 'title' => get_the_title($p),
    'slug' => $p->post_name, 'link' => get_permalink($p), 'date' => $p->post_date, 'modified' => $p->post_modified,
    'author' => get_the_author_meta('display_name', $p->post_author), 'parent' => $p->post_parent ?: null,
    'excerpt' => wp_trim_words(wp_strip_all_tags($p->post_excerpt ?: $p->post_content), 30),
  ];
}

/** Hide values of options/keys that look like secrets. */
function scmcp_redact($key, $value) {
  if (preg_match('/(pass(word)?|secret|token|api[_-]?key|license|private|salt|auth_key|nonce)/i', (string)$key)) {
    return is_scalar($value) && $value !== '' ? '••••• (hidden; secret)' : $value;
  }
  return $value;
}

/** Truncate long strings in nested data (for logs). */
function scmcp_shorten($v, $len = 300) {
  if (is_array($v)) { $o = []; foreach ($v as $k => $x) $o[$k] = scmcp_shorten(scmcp_redact($k, $x), $len); return $o; }
  if (is_string($v) && strlen($v) > $len) return substr($v, 0, $len) . '… (' . strlen($v) . ' chars)';
  return $v;
}

/** Resolve a list of term names/ids/slugs into term ids, creating missing ones if allowed. */
function scmcp_resolve_terms($taxonomy, $terms, $create = true) {
  $ids = [];
  foreach (scmcp_list($terms) as $t) {
    if (is_numeric($t)) { $ids[] = (int)$t; continue; }
    $term = get_term_by('name', $t, $taxonomy) ?: get_term_by('slug', sanitize_title($t), $taxonomy);
    if ($term) { $ids[] = (int)$term->term_id; continue; }
    if ($create) { $r = wp_insert_term($t, $taxonomy); if (!is_wp_error($r)) $ids[] = (int)$r['term_id']; }
  }
  return $ids;
}

function scmcp_plugin_active($file) {
  if (!function_exists('is_plugin_active')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
  return is_plugin_active($file);
}

/** Download a remote URL into the media library. Returns attachment id. */
function scmcp_sideload($url, $post_id = 0, $title = '', $alt = '') {
  scmcp_admin_includes();
  if (!wp_http_validate_url($url)) scmcp_fail('Invalid or unsafe URL: ' . $url);
  $tmp = download_url($url, 60);
  scmcp_wp($tmp);
  $name = basename(parse_url($url, PHP_URL_PATH)) ?: 'file';
  if (!preg_match('/\.[a-z0-9]{2,5}$/i', $name)) {
    $mime = wp_get_image_mime($tmp);
    $ext = $mime ? (wp_get_default_extension_for_mime_type($mime) ?: 'jpg') : 'bin';
    $name .= '.' . $ext;
  }
  $id = media_handle_sideload(['name' => sanitize_file_name($name), 'tmp_name' => $tmp], $post_id, $title ?: null);
  if (is_wp_error($id)) { @unlink($tmp); scmcp_fail($id->get_error_message()); }
  if ($alt !== '') update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($alt));
  return $id;
}

function scmcp_media_summary($id) {
  $p = get_post($id);
  if (!$p || $p->post_type !== 'attachment') return null;
  $meta = wp_get_attachment_metadata($id);
  return [
    'id' => $p->ID, 'title' => $p->post_title, 'url' => wp_get_attachment_url($id), 'mime' => $p->post_mime_type,
    'alt' => get_post_meta($id, '_wp_attachment_image_alt', true), 'caption' => $p->post_excerpt, 'description' => $p->post_content,
    'width' => $meta['width'] ?? null, 'height' => $meta['height'] ?? null, 'filesize' => $meta['filesize'] ?? null,
    'attached_to' => $p->post_parent ?: null, 'date' => $p->post_date,
  ];
}
