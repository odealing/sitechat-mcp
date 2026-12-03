<?php
// In-memory posts + post meta for builder tests (slashing behaves like WordPress).
$GLOBALS['__posts'] = []; $GLOBALS['__meta'] = []; $GLOBALS['__pid'] = 100;
class WP_Post { public $ID, $post_title = '', $post_content = '', $post_type = 'page', $post_status = 'publish', $post_excerpt = '', $post_parent = 0, $menu_order = 0, $post_modified = '2026-01-01'; function __construct($a) { foreach ($a as $k => $v) $this->$k = $v; } }
function map_deep($v, $cb) { if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = map_deep($x, $cb); } elseif (is_object($v)) { foreach (get_object_vars($v) as $k => $x) $v->$k = map_deep($x, $cb); } else $v = $cb($v); return $v; }
function stripslashes_deep($v) { return map_deep($v, function ($s) { return is_string($s) ? stripslashes($s) : $s; }); }
function wp_insert_post($a, $e = false) { $a = stripslashes_deep($a); $id = ++$GLOBALS['__pid']; $GLOBALS['__posts'][$id] = new WP_Post(array_merge(['ID' => $id], $a)); return $id; }
function wp_update_post($a, $e = false) { $a = stripslashes_deep($a); $p = $GLOBALS['__posts'][$a['ID']] ?? null; if (!$p) return 0; foreach ($a as $k => $v) $p->$k = $v; return $a['ID']; }
function get_post($id) { return $GLOBALS['__posts'][(int)(is_object($id) ? $id->ID : $id)] ?? null; }
function get_post_field($f, $id) { $p = get_post($id); return $p ? $p->$f : ''; }
function get_the_title($id) { return get_post_field('post_title', $id); }
function get_permalink($id) { return 'https://example.com/?p=' . (int)$id; }
function get_edit_post_link($id) { return 'https://example.com/wp-admin/post.php?post=' . (int)$id . '&action=edit'; }
function get_post_type($id) { return get_post_field('post_type', $id); }
function get_post_meta($id, $k = '', $single = false) { if ($k === '') return array_map(function ($v) { return [is_array($v) || is_object($v) ? serialize($v) : $v]; }, $GLOBALS['__meta'][$id] ?? []); $v = $GLOBALS['__meta'][$id][$k] ?? ($single ? '' : []); return $single ? (is_object($v) ? clone_deep($v) : $v) : [$v]; }
function clone_deep($v) { return unserialize(serialize($v)); }
function update_post_meta($id, $k, $v) { $GLOBALS['__meta'][$id][$k] = stripslashes_deep(is_object($v) || is_array($v) ? clone_deep($v) : $v); return true; }
function add_post_meta($id, $k, $v) { return update_post_meta($id, $k, $v); }
function delete_post_meta($id, $k) { unset($GLOBALS['__meta'][$id][$k]); return true; }
function metadata_exists($t, $id, $k) { return isset($GLOBALS['__meta'][$id]) && array_key_exists($k, $GLOBALS['__meta'][$id]); }
function wp_get_theme() { return new class { function get_template() { return 'twentytwentyfive'; } }; }
function post_type_exists($t) { return in_array($t, ['post', 'page', 'wp_block', 'elementor_library'], true); }
function get_post_types($a = []) { return ['post' => 'post', 'page' => 'page']; }
function get_posts($a) { return array_values(array_filter($GLOBALS['__posts'], function ($p) use ($a) { return $p->post_type === $a['post_type']; })); }
function sanitize_title($s) { return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $s), '-')); }
function is_email($e) { return (bool)filter_var($e, FILTER_VALIDATE_EMAIL); }
function wp_mail($to, $s, $b) { $GLOBALS['__mail'][] = [$to, $s, $b]; return true; }
function human_time_diff($a, $b = 0) { return abs(($b ?: time()) - $a) . ' sec'; }
function wp_get_attachment_url($id) { return 'https://example.com/wp-content/uploads/img' . $id . '.jpg'; }
function wp_specialchars_decode($s) { return $s; }
function taxonomy_exists($t) { return false; }
if (!defined('HOUR_IN_SECONDS')) define('HOUR_IN_SECONDS', 3600);
function shortcode_parse_atts($text) {
  $atts = []; $pattern = '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|\'([^\']*)\'(?:\s|$)|(\S+)(?:\s|$)/';
  if (preg_match_all($pattern, $text, $match, PREG_SET_ORDER)) { foreach ($match as $m) { if (!empty($m[1])) $atts[strtolower($m[1])] = stripcslashes($m[2]); elseif (!empty($m[3])) $atts[strtolower($m[3])] = stripcslashes($m[4]); elseif (!empty($m[5])) $atts[strtolower($m[5])] = stripcslashes($m[6]); elseif (isset($m[7]) && strlen($m[7])) $atts[] = stripcslashes($m[7]); elseif (isset($m[8]) && strlen($m[8])) $atts[] = stripcslashes($m[8]); elseif (isset($m[9])) $atts[] = stripcslashes($m[9]); } } else $atts = ltrim($text);
  return $atts;
}
// Minimal block parser/serializer with WordPress' shapes (blockName, attrs, innerBlocks, innerHTML, innerContent)
function parse_blocks($s) {
  $re = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+((?:(?!}\s+\/?-->).)*?}\s+)?(\/)?-->/s';
  $out = []; $stack = []; $pos = 0;
  $free = function ($html) use (&$out, &$stack) { if ($html === '') return; if ($stack) { $t = &$stack[count($stack) - 1]; $t['innerHTML'] .= $html; $t['innerContent'][] = $html; } else $out[] = ['blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => $html, 'innerContent' => [$html]]; };
  while (preg_match($re, $s, $m, PREG_OFFSET_CAPTURE, $pos)) {
    $free(substr($s, $pos, $m[0][1] - $pos)); $pos = $m[0][1] + strlen($m[0][0]);
    $name = ($m[2][0] ?? '' ?: 'core/') . $m[3][0]; $attrs = isset($m[4]) && $m[4][0] !== '' ? json_decode($m[4][0], true) : [];
    $b = ['blockName' => $name, 'attrs' => $attrs ?: [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
    if (!empty($m[5][0])) { if ($stack) { $t = &$stack[count($stack) - 1]; $t['innerBlocks'][] = $b; $t['innerContent'][] = null; unset($t); } else $out[] = $b; continue; }
    if ($m[1][0] === '/') { $done = array_pop($stack); if ($stack) { $t = &$stack[count($stack) - 1]; $t['innerBlocks'][] = $done; $t['innerContent'][] = null; unset($t); } else $out[] = $done; continue; }
    $stack[] = $b;
  }
  $free(substr($s, $pos));
  return $out;
}
function serialize_block($b) {
  if (!$b['blockName']) return implode('', array_filter($b['innerContent'], 'is_string'));
  $name = strpos($b['blockName'], 'core/') === 0 ? substr($b['blockName'], 5) : $b['blockName'];
  $attrs = $b['attrs'] ? ' ' . json_encode($b['attrs'], JSON_UNESCAPED_SLASHES) : '';
  $i = 0; $inner = '';
  foreach ($b['innerContent'] as $c) $inner .= is_string($c) ? $c : serialize_block($b['innerBlocks'][$i++]);
  return $inner === '' && !$b['innerContent'] ? "<!-- wp:$name$attrs /-->" : "<!-- wp:$name$attrs -->$inner<!-- /wp:$name -->";
}
function serialize_blocks($bs) { return implode('', array_map('serialize_block', $bs)); }
function esc_sql($s) { return is_array($s) ? array_map("esc_sql", $s) : addslashes($s); }
function size_format($b) { return round($b / 1048576, 1) . ' MB'; }
function wp_max_upload_size() { return 8 * 1048576; }
function wp_image_editor_supports($a = []) { return true; }

// Simulated suites test MCP features, not licensing: give the stub site a verified license record.
add_action('plugins_loaded', function () {
  if (function_exists('scmcp_license_save') && !getenv('SCMCP_TEST_NO_LICENSE')) scmcp_license_save(['key' => scmcp_license_encrypt('SIMULATED-TEST-KEY'), 'product_id' => 2542, 'instance' => 'sim', 'activated_url' => scmcp_license_site_id(), 'status' => 'active', 'last_success' => time(), 'last_attempt' => time()]);
}, 1);
