<?php
if (!defined('ABSPATH')) exit;

/**
 * Page builder engine.
 *
 * One model for every builder so the AI can read and edit any page the same way:
 *   - Elementor ........ _elementor_data (JSON tree: elements[])      ids = Elementor element ids
 *   - Bricks ........... _bricks_page_content_2 (flat list + parent)  ids = Bricks element ids
 *   - Beaver Builder ... _fl_builder_data (flat nodes + parent)        ids = node ids
 *   - Oxygen ........... ct_builder_json (tree: children[])           ids = Oxygen ids (text edits only)
 *   - WPBakery / Visual Composer, Divi 4, Avada/Fusion, classic shortcodes ... post_content shortcodes  ids = "s:0.1.2" paths
 *   - Gutenberg / block editor ... post_content blocks                ids = "b:0.1" paths
 * Every write first stores a backup (last 5 per page) that builder_restore can bring back.
 */

const SCMCP_BUILDERS = [
  'elementor' => 'Elementor', 'wpbakery' => 'WPBakery Page Builder (Visual Composer)', 'divi' => 'Divi Builder', 'beaver' => 'Beaver Builder',
  'bricks' => 'Bricks', 'oxygen' => 'Oxygen', 'avada' => 'Avada / Fusion Builder', 'gutenberg' => 'Block editor (Gutenberg)', 'classic' => 'Classic editor / shortcodes',
];

function scmcp_b_installed() {
  $theme = wp_get_theme(); $tpl = strtolower($theme->get_template());
  return array_filter([
    'elementor' => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION . (defined('ELEMENTOR_PRO_VERSION') ? ' (Pro ' . ELEMENTOR_PRO_VERSION . ')' : '') : null,
    'wpbakery' => defined('WPB_VC_VERSION') ? WPB_VC_VERSION : null,
    'divi' => defined('ET_BUILDER_VERSION') ? ET_BUILDER_VERSION : (in_array($tpl, ['divi', 'extra'], true) ? 'theme' : null),
    'beaver' => defined('FL_BUILDER_VERSION') ? FL_BUILDER_VERSION : null,
    'bricks' => defined('BRICKS_VERSION') ? BRICKS_VERSION : ($tpl === 'bricks' ? 'theme' : null),
    'oxygen' => defined('CT_VERSION') ? CT_VERSION : null,
    'avada' => defined('FUSION_BUILDER_VERSION') ? FUSION_BUILDER_VERSION : null,
    'gutenberg' => get_bloginfo('version'),
  ]);
}

function scmcp_b_bricks_key() { return defined('BRICKS_DB_PAGE_CONTENT') ? BRICKS_DB_PAGE_CONTENT : '_bricks_page_content_2'; }

/** Which builder a post is built with. */
function scmcp_b_detect($id) {
  $c = (string)get_post_field('post_content', $id);
  if (get_post_meta($id, '_elementor_edit_mode', true) === 'builder') return 'elementor';
  if (get_post_meta($id, scmcp_b_bricks_key(), true) && get_post_meta($id, '_bricks_editor_mode', true) !== 'wordpress') return 'bricks';
  if (get_post_meta($id, '_fl_builder_enabled', true)) return 'beaver';
  if (get_post_meta($id, 'ct_builder_json', true) || get_post_meta($id, 'ct_builder_shortcodes', true)) return 'oxygen';
  if (strpos($c, '[vc_row') !== false || get_post_meta($id, '_wpb_vc_js_status', true) === 'true') return 'wpbakery';
  if (strpos($c, '[et_pb_section') !== false) return 'divi';
  if (strpos($c, '[fusion_builder_container') !== false) return 'avada';
  if (strpos($c, '<!-- wp:') !== false) return 'gutenberg';
  return 'classic';
}

function scmcp_b_family($b) {
  if ($b === 'elementor' || $b === 'oxygen') return 'tree';
  if ($b === 'bricks' || $b === 'beaver') return 'flat';
  if ($b === 'gutenberg') return 'blocks';
  return 'shortcode';
}

/* ------------------------------------------------------------------ backups */

const SCMCP_B_META = ['_elementor_data', '_elementor_page_settings', '_elementor_edit_mode', '_fl_builder_data', '_fl_builder_draft', '_fl_builder_enabled', 'ct_builder_json', 'ct_builder_shortcodes', '_et_pb_use_builder', '_wpb_vc_js_status', '_bricks_editor_mode'];

function scmcp_slash_deep($v) { return map_deep($v, function ($s) { return is_string($s) ? addslashes($s) : $s; }); }

function scmcp_b_backup($id, $note) {
  $snap = ['time' => gmdate('Y-m-d H:i:s'), 'note' => substr($note, 0, 200), 'by' => (string)($GLOBALS['scmcp_client_name'] ?? ''), 'builder' => scmcp_b_detect($id), 'content' => get_post_field('post_content', $id), 'meta' => []];
  foreach (array_merge(SCMCP_B_META, [scmcp_b_bricks_key()]) as $k) { if (metadata_exists('post', $id, $k)) $snap['meta'][$k] = get_post_meta($id, $k, true); }
  $list = get_post_meta($id, '_scmcp_builder_backups', true);
  $list = is_array($list) ? $list : [];
  array_unshift($list, $snap);
  update_post_meta($id, '_scmcp_builder_backups', scmcp_slash_deep(array_slice($list, 0, 5)));
}

function scmcp_b_restore($id, $index) {
  $list = get_post_meta($id, '_scmcp_builder_backups', true);
  if (!is_array($list) || !isset($list[$index])) scmcp_fail('No backup #' . $index . ' for this page. Use builder_backups to list them.');
  $snap = $list[$index];
  scmcp_b_backup($id, 'Before restoring backup from ' . $snap['time']);
  foreach (array_merge(SCMCP_B_META, [scmcp_b_bricks_key()]) as $k) {
    if (array_key_exists($k, $snap['meta'])) update_post_meta($id, $k, scmcp_slash_deep($snap['meta'][$k])); else delete_post_meta($id, $k);
  }
  scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => $snap['content']]), true));
  scmcp_b_after_save($id, $snap['builder']);
  return $snap;
}

/* ---------------------------------------------------------------- load/save */

/** Returns ['builder','family','data'] where data is the native structure. */
function scmcp_b_load($id, $builder = null) {
  if (!get_post($id)) scmcp_fail("Post $id not found.");
  $b = $builder ?: scmcp_b_detect($id);
  switch ($b) {
    case 'elementor':
      $raw = get_post_meta($id, '_elementor_data', true);
      $data = is_array($raw) ? $raw : json_decode((string)$raw, true);
      return ['builder' => $b, 'family' => 'tree', 'kids' => 'elements', 'set' => 'settings', 'data' => is_array($data) ? $data : []];
    case 'oxygen':
      $j = json_decode((string)get_post_meta($id, 'ct_builder_json', true), true);
      return ['builder' => $b, 'family' => 'tree', 'kids' => 'children', 'set' => 'options', 'data' => is_array($j) ? ($j['children'] ?? []) : [], 'root' => $j];
    case 'bricks':
      $d = get_post_meta($id, scmcp_b_bricks_key(), true);
      return ['builder' => $b, 'family' => 'flat', 'data' => is_array($d) ? array_values($d) : []];
    case 'beaver':
      $d = get_post_meta($id, '_fl_builder_data', true);
      return ['builder' => $b, 'family' => 'flat', 'data' => is_array($d) ? $d : []];
    case 'gutenberg':
      return ['builder' => $b, 'family' => 'blocks', 'data' => parse_blocks((string)get_post_field('post_content', $id))];
    default:
      return ['builder' => $b, 'family' => 'shortcode', 'data' => scmcp_sc_parse((string)get_post_field('post_content', $id))];
  }
}

function scmcp_b_save($id, array $doc, $note) {
  scmcp_b_backup($id, $note);
  $b = $doc['builder']; $data = $doc['data'];
  switch ($b) {
    case 'elementor':
      $saved = false;
      if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->documents)) {
        $d = \Elementor\Plugin::$instance->documents->get($id, false);
        if ($d) $saved = (bool)$d->save(['elements' => $data]);
      }
      if (!$saved) {
        update_post_meta($id, '_elementor_data', wp_slash(wp_json_encode($data)));
        update_post_meta($id, '_elementor_edit_mode', 'builder');
        if (!get_post_meta($id, '_elementor_template_type', true)) update_post_meta($id, '_elementor_template_type', get_post_type($id) === 'page' ? 'wp-page' : 'wp-post');
        if (defined('ELEMENTOR_VERSION')) update_post_meta($id, '_elementor_version', ELEMENTOR_VERSION);
      }
      break;
    case 'oxygen':
      $root = $doc['root'] ?: ['id' => 0, 'name' => 'root', 'depth' => 0];
      $root['children'] = $data;
      update_post_meta($id, 'ct_builder_json', wp_slash(wp_json_encode($root)));
      break;
    case 'bricks':
      update_post_meta($id, scmcp_b_bricks_key(), scmcp_slash_deep(array_values($data)));
      update_post_meta($id, '_bricks_editor_mode', 'bricks');
      break;
    case 'beaver':
      update_post_meta($id, '_fl_builder_data', scmcp_slash_deep($data));
      update_post_meta($id, '_fl_builder_draft', scmcp_slash_deep($data));
      update_post_meta($id, '_fl_builder_enabled', 1);
      break;
    case 'gutenberg':
      scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks($data)]), true));
      break;
    default:
      scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => scmcp_sc_serialize($data)]), true));
      if ($b === 'divi') update_post_meta($id, '_et_pb_use_builder', 'on');
      if ($b === 'wpbakery') update_post_meta($id, '_wpb_vc_js_status', 'true');
  }
  scmcp_b_after_save($id, $b);
}

/** Clear builder CSS for one post (or everything when $id = 0) and purge page caches. */
function scmcp_b_after_save($id, $b = null) {
  $done = [];
  if (defined('ELEMENTOR_VERSION')) {
    if ($id && class_exists('\Elementor\Core\Files\CSS\Post')) { \Elementor\Core\Files\CSS\Post::create($id)->delete(); $done[] = 'elementor-css'; }
    elseif (!$id && class_exists('\Elementor\Plugin')) { \Elementor\Plugin::$instance->files_manager->clear_cache(); $done[] = 'elementor-css'; }
  }
  if (class_exists('FLBuilderModel')) {
    if ($id && method_exists('FLBuilderModel', 'delete_all_asset_cache')) { FLBuilderModel::delete_all_asset_cache($id); $done[] = 'beaver-css'; }
    elseif (!$id && method_exists('FLBuilderModel', 'delete_asset_cache_for_all_posts')) { FLBuilderModel::delete_asset_cache_for_all_posts(); $done[] = 'beaver-css'; }
  }
  if (class_exists('ET_Core_PageResource') && method_exists('ET_Core_PageResource', 'remove_static_resources')) { ET_Core_PageResource::remove_static_resources($id ?: 'all', 'all'); $done[] = 'divi-css'; }
  if ($id && function_exists('vc_build_shortcodes_custom_css')) { /* WPBakery rebuilds its per-page CSS on save */ delete_post_meta($id, '_wpb_shortcodes_custom_css_updated'); }
  if (function_exists('scmcp_purge')) { scmcp_purge($id ? 'post' : 'all', $id ?: null); $done[] = 'page-cache'; }
  return $done;
}

/* -------------------------------------------------------- shortcode parser */

/** Parse content into a tree of ['tag','attrs_raw','attrs','children','closed'] and ['text'] nodes. Round-trips exactly. */
function scmcp_sc_parse($s) {
  $re = '/\[(\/?)([A-Za-z_][\w-]*)((?:[^\[\]"\']|"[^"]*"|\'[^\']*\')*?)(\/?)\]/';
  preg_match_all($re, $s, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
  $root = ['tag' => '#root', 'children' => []];
  $stack = [&$root];
  $pos = 0;
  foreach ($m as $t) {
    $off = $t[0][1];
    if ($off > $pos) $stack[count($stack) - 1]['children'][] = ['text' => substr($s, $pos, $off - $pos)];
    $pos = $off + strlen($t[0][0]);
    $tag = $t[2][0];
    if ($t[1][0] === '/') {
      $found = -1;
      for ($i = count($stack) - 1; $i > 0; $i--) if ($stack[$i]['tag'] === $tag) { $found = $i; break; }
      if ($found < 0) { $stack[count($stack) - 1]['children'][] = ['text' => $t[0][0]]; continue; }
      while (count($stack) - 1 > $found) scmcp_sc_unwind($stack);
      $stack[$found]['closed'] = true;
      array_pop($stack);
      continue;
    }
    $node = ['tag' => $tag, 'attrs_raw' => $t[3][0] . $t[4][0], 'attrs' => shortcode_parse_atts(trim($t[3][0])) ?: [], 'children' => [], 'closed' => false, 'self' => $t[4][0] === '/'];
    if (!is_array($node['attrs'])) $node['attrs'] = [];
    $parent = &$stack[count($stack) - 1];
    $parent['children'][] = $node;
    if (!$node['self']) $stack[] = &$parent['children'][count($parent['children']) - 1];
    unset($parent);
  }
  if ($pos < strlen($s)) $stack[count($stack) - 1]['children'][] = ['text' => substr($s, $pos)];
  while (count($stack) > 1) scmcp_sc_unwind($stack);
  return $root['children'];
}

/** An opened tag that never closed is a self-closing shortcode: move its children up after it. */
function scmcp_sc_unwind(array &$stack) {
  $n = count($stack) - 1;
  $kids = $stack[$n]['children'];
  $stack[$n]['children'] = [];
  array_pop($stack);
  $p = &$stack[count($stack) - 1]['children'];
  foreach ($kids as $k) $p[] = $k;
}

function scmcp_sc_serialize(array $nodes) {
  $o = '';
  foreach ($nodes as $n) {
    if (isset($n['text'])) { $o .= $n['text']; continue; }
    $o .= '[' . $n['tag'] . $n['attrs_raw'] . ']' . scmcp_sc_serialize($n['children']) . (!empty($n['closed']) ? '[/' . $n['tag'] . ']' : '');
  }
  return $o;
}

function scmcp_sc_attrs_string(array $attrs) {
  $o = '';
  foreach ($attrs as $k => $v) {
    $v = str_replace(['"', '[', ']'], ['&quot;', '&#91;', '&#93;'], (string)$v);
    $o .= is_int($k) ? ' "' . $v . '"' : ' ' . $k . '="' . $v . '"';
  }
  return $o;
}

/* ------------------------------------------------------- outline & texts */

const SCMCP_TEXT_KEYS = ['title', 'text', 'editor', 'description', 'title_text', 'description_text', 'button_text', 'html', 'content', 'heading', 'sub_heading', 'subtitle', 'caption', 'label', 'placeholder', 'tab_title', 'tab_content', 'item_title', 'item_description', 'alert_title', 'alert_description', 'testimonial_content', 'testimonial_name', 'testimonial_job', 'prefix', 'suffix', 'before_text', 'after_text', 'highlighted_text', 'rotating_text', 'link_text', 'ct_content', 'btn_text', 'quote', 'name', 'job', 'question', 'answer', 'price', 'period', 'footer_additional_info', 'url', 'alt', 'src', 'button_url', 'link', 'image', 'textarea_html', 'custom_heading'];

/** Collect editable text-like leaves: [ 'path' => value ]. Works on arrays and objects. */
function scmcp_b_texts($v, $prefix = '', &$out = [], $depth = 0) {
  if ($depth > 6) return $out;
  foreach ((array)$v as $k => $val) {
    $path = $prefix === '' ? (string)$k : $prefix . '.' . $k;
    if (is_array($val) || is_object($val)) { scmcp_b_texts($val, $path, $out, $depth + 1); continue; }
    if (!is_string($val) || $val === '' || (is_string($k) && $k[0] === '_')) continue;
    $key = is_string($k) ? strtolower($k) : '';
    if ($key === 'url' || $key === 'src' || $key === 'button_url' || $key === 'link') { if (preg_match('#^(https?:|/|mailto:|tel:|\#)#', $val)) $out[$path] = $val; continue; }
    if (preg_match('/^(#|rgba?\(|hsla?\(|var\(--|\d+(\.\d+)?(px|em|rem|%|vh|vw)?( |$))/i', $val)) continue;
    if (!preg_match('/\pL/u', $val)) continue;
    if (in_array($key, SCMCP_TEXT_KEYS, true) || is_int($k) && strlen($val) > 3 || strpos($val, ' ') !== false || strpos($val, '<') !== false) $out[$path] = $val;
  }
  return $out;
}

function scmcp_b_snip($s, $n = 140) { $s = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string)$s))); return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s; }

/** Flat outline of a page: one row per element with id, type, depth, and its texts. */
function scmcp_b_outline(array $doc, $full = false) {
  $rows = [];
  $n = $full ? 5000 : 140;
  $add = function ($id, $type, $depth, $texts, $extra = []) use (&$rows, $n) {
    $t = [];
    foreach ($texts as $k => $v) $t[$k] = $n >= 5000 ? $v : scmcp_b_snip($v, $n);
    $rows[] = array_merge(['id' => (string)$id, 'type' => $type, 'depth' => $depth], $t ? ['texts' => $t] : [], $extra);
  };
  switch ($doc['family']) {
    case 'tree':
      $walk = function ($els, $depth) use (&$walk, $add, $doc) {
        foreach ($els as $e) {
          $type = $doc['builder'] === 'elementor' ? (($e['elType'] ?? '') === 'widget' ? ($e['widgetType'] ?? 'widget') : ($e['elType'] ?? '?')) : ($e['name'] ?? '?');
          $st = (array)($e['settings'] ?? []);
          $hidden = !empty($st['hide_desktop']) && !empty($st['hide_mobile']) ? ['hidden' => true] : [];
          $add($e['id'] ?? '?', $type, $depth, scmcp_b_texts($e[$doc['set']] ?? []), $hidden);
          if (!empty($e[$doc['kids']])) $walk($e[$doc['kids']], $depth + 1);
        }
      };
      $walk($doc['data'], 0);
      break;
    case 'flat':
      if ($doc['builder'] === 'bricks') {
        $by = []; foreach ($doc['data'] as $e) $by[$e['id']] = $e;
        $walk = function ($ids, $depth) use (&$walk, $by, $add) { foreach ($ids as $i) { if (!isset($by[$i])) continue; $e = $by[$i]; $add($i, $e['name'] ?? '?', $depth, scmcp_b_texts($e['settings'] ?? [])); $walk($e['children'] ?? [], $depth + 1); } };
        $walk(array_map(function ($e) { return $e['id']; }, array_values(array_filter($doc['data'], function ($e) { return empty($e['parent']); }))), 0);
      } else {
        $kids = [];
        foreach ($doc['data'] as $nid => $node) { $node = (object)$node; $kids[(string)($node->parent ?? '')][] = $nid; }
        foreach ($kids as &$l) usort($l, function ($a, $b) use ($doc) { return ((object)$doc['data'][$a])->position <=> ((object)$doc['data'][$b])->position; });
        unset($l);
        $walk = function ($pid, $depth) use (&$walk, $kids, $doc, $add) { foreach ($kids[$pid] ?? [] as $nid) { $node = (object)$doc['data'][$nid]; $type = $node->type === 'module' ? ($node->settings->type ?? 'module') : $node->type; $add($nid, $type, $depth, scmcp_b_texts($node->settings ?? [])); $walk((string)$nid, $depth + 1); } };
        $walk('', 0);
      }
      break;
    case 'blocks':
      $walk = function ($blocks, $path, $depth) use (&$walk, $add) {
        foreach ($blocks as $i => $bl) {
          if (empty($bl['blockName']) && trim((string)$bl['innerHTML']) === '') continue;
          $id = 'b:' . ($path === '' ? $i : $path . '.' . $i);
          $texts = [];
          if (empty($bl['innerBlocks']) && trim(wp_strip_all_tags((string)$bl['innerHTML'])) !== '') $texts['html'] = $bl['innerHTML'];
          foreach (scmcp_b_texts($bl['attrs'] ?? []) as $k => $v) $texts['attrs.' . $k] = $v;
          $add($id, $bl['blockName'] ?: 'html', $depth, $texts);
          if (!empty($bl['innerBlocks'])) $walk($bl['innerBlocks'], substr($id, 2), $depth + 1);
        }
      };
      $walk($doc['data'], '', 0);
      break;
    default:
      $walk = function ($nodes, $path, $depth) use (&$walk, $add) {
        foreach ($nodes as $i => $nd) {
          $id = 's:' . ($path === '' ? $i : $path . '.' . $i);
          if (isset($nd['text'])) { if (trim(wp_strip_all_tags($nd['text'])) !== '') $add($id, '#text', $depth, ['content' => $nd['text']]); continue; }
          $texts = [];
          foreach (scmcp_b_texts($nd['attrs']) as $k => $v) $texts['attrs.' . $k] = $v;
          $onlyText = $nd['children'] && count(array_filter($nd['children'], function ($c) { return !isset($c['text']); })) === 0;
          if ($onlyText && trim(wp_strip_all_tags(implode('', array_column($nd['children'], 'text')))) !== '') $texts['content'] = implode('', array_column($nd['children'], 'text'));
          $hidden = (($nd['attrs']['disable_element'] ?? '') === 'yes' || ($nd['attrs']['disabled_on'] ?? '') === 'on|on|on') ? ['hidden' => true] : [];
          $add($id, $nd['tag'], $depth, $texts, $hidden);
          if (!$onlyText && $nd['children']) $walk($nd['children'], substr($id, 2), $depth + 1);
        }
      };
      $walk($doc['data'], '', 0);
  }
  return $rows;
}

/* -------------------------------------------------- locating & editing */

/** For path-style ids ("s:0.1" / "b:2") return the index path. */
function scmcp_b_path($id, $prefix) {
  if (strpos((string)$id, $prefix . ':') !== 0) scmcp_fail("Element id \"$id\" is not valid for this page. Use builder_get to see the ids.");
  return array_map('intval', explode('.', substr($id, 2)));
}

/** Reference to the sibling list holding the element, plus its index. Works for tree / blocks / shortcode docs. */
function &scmcp_b_locate(array &$doc, $id, &$index) {
  $null = null;
  if ($doc['family'] === 'tree') {
    $path = scmcp_b_find_path($doc['data'], (string)$id, $doc['kids']);
    if ($path === null) scmcp_fail("Element \"$id\" not found on this page. Use builder_get to see the ids.");
  } else {
    $path = scmcp_b_path($id, $doc['family'] === 'blocks' ? 'b' : 's');
  }
  $kids = $doc['family'] === 'tree' ? $doc['kids'] : ($doc['family'] === 'blocks' ? 'innerBlocks' : 'children');
  $list = &$doc['data'];
  for ($i = 0; $i < count($path) - 1; $i++) {
    if (!isset($list[$path[$i]][$kids])) scmcp_fail("Element \"$id\" not found.");
    $list = &$list[$path[$i]][$kids];
  }
  $index = end($path);
  if (!isset($list[$index])) scmcp_fail("Element \"$id\" not found.");
  return $list;
}

function scmcp_b_find_path($els, $id, $kids, $prefix = []) {
  foreach ($els as $i => $e) {
    if ((string)($e['id'] ?? '') === $id) return array_merge($prefix, [$i]);
    if (!empty($e[$kids]) && ($p = scmcp_b_find_path($e[$kids], $id, $kids, array_merge($prefix, [$i])))) return $p;
  }
  return null;
}

/** Set a dotted path on an array/object tree. */
function scmcp_b_set(&$target, $path, $value) {
  $keys = explode('.', $path);
  $ref = &$target;
  foreach ($keys as $i => $k) {
    $last = $i === count($keys) - 1;
    if (is_object($ref)) {
      if ($last) { $ref->$k = $value; return; }
      if (!isset($ref->$k) || (!is_array($ref->$k) && !is_object($ref->$k))) $ref->$k = new stdClass();
      $ref = &$ref->$k;
    } else {
      if (!is_array($ref)) $ref = [];
      if ($last) { $ref[$k] = $value; return; }
      if (!isset($ref[$k]) || (!is_array($ref[$k]) && !is_object($ref[$k]))) $ref[$k] = [];
      $ref = &$ref[$k];
    }
  }
}

/** Apply {path: value} changes to one element. Returns list of changed paths. */
function scmcp_b_update_element(array &$doc, $id, array $set) {
  $changed = [];
  switch ($doc['family']) {
    case 'tree':
      if ($doc['builder'] === 'oxygen') scmcp_fail('Oxygen pages support text changes through builder_replace_text. Structural edits need the Oxygen editor.');
      $list = &scmcp_b_locate($doc, $id, $idx);
      foreach ($set as $p => $v) { $p = preg_replace('/^settings\./', '', $p); scmcp_b_set($list[$idx][$doc['set']], $p, $v); $changed[] = $p; }
      break;
    case 'flat':
      if ($doc['builder'] === 'bricks') {
        foreach ($doc['data'] as &$e) if ((string)$e['id'] === (string)$id) { foreach ($set as $p => $v) { $p = preg_replace('/^settings\./', '', $p); scmcp_b_set($e['settings'], $p, $v); $changed[] = $p; } }
        unset($e);
      } else {
        if (!isset($doc['data'][$id])) break;
        $node = $doc['data'][$id];
        if (!is_object($node->settings ?? null)) $node->settings = (object)($node->settings ?? []);
        foreach ($set as $p => $v) { $p = preg_replace('/^settings\./', '', $p); scmcp_b_set($node->settings, $p, $v); $changed[] = $p; }
      }
      if (!$changed) scmcp_fail("Element \"$id\" not found on this page.");
      break;
    case 'blocks':
      $list = &scmcp_b_locate($doc, $id, $idx);
      foreach ($set as $p => $v) {
        if ($p === 'html') {
          if (!empty($list[$idx]['innerBlocks'])) scmcp_fail('This block contains other blocks; edit the inner blocks instead.');
          $list[$idx]['innerHTML'] = (string)$v; $list[$idx]['innerContent'] = [(string)$v];
        } else scmcp_b_set($list[$idx]['attrs'], preg_replace('/^attrs\./', '', $p), $v);
        $changed[] = $p;
      }
      break;
    default:
      $list = &scmcp_b_locate($doc, $id, $idx);
      if (isset($list[$idx]['text'])) {
        if (array_keys($set) !== ['content']) scmcp_fail('This is a text node; only "content" can be set.');
        $list[$idx]['text'] = (string)$set['content']; $changed[] = 'content';
        break;
      }
      $attrsChanged = false;
      foreach ($set as $p => $v) {
        if ($p === 'content') { $list[$idx]['children'] = [['text' => (string)$v]]; $list[$idx]['closed'] = true; }
        else { $list[$idx]['attrs'][preg_replace('/^attrs\./', '', $p)] = (string)$v; $attrsChanged = true; }
        $changed[] = $p;
      }
      if ($attrsChanged) $list[$idx]['attrs_raw'] = scmcp_sc_attrs_string($list[$idx]['attrs']) . (!empty($list[$idx]['self']) ? ' /' : '');
  }
  return $changed;
}

/* ------------------------------------------------------ new id helpers */

function scmcp_b_eid() { return substr(md5(uniqid('', true) . mt_rand()), 0, 7); }
function scmcp_b_bid() { $c = 'abcdefghijklmnopqrstuvwxyz'; $o = ''; for ($i = 0; $i < 6; $i++) $o .= $c[mt_rand(0, 25)]; return $o; }

/** Give a copied Elementor/Oxygen tree new ids. */
function scmcp_b_reid(array $els, $kids = 'elements') {
  foreach ($els as &$e) { $e['id'] = scmcp_b_eid(); if (!empty($e[$kids])) $e[$kids] = scmcp_b_reid($e[$kids], $kids); }
  return $els;
}

/** Copy of Bricks elements with fresh ids (keeps parent/children links). */
function scmcp_b_bricks_reid(array $els, $newRootParent = 0) {
  $map = [];
  foreach ($els as $e) $map[(string)$e['id']] = scmcp_b_bid();
  foreach ($els as &$e) {
    $e['id'] = $map[(string)$e['id']];
    $e['parent'] = isset($map[(string)($e['parent'] ?? '')]) ? $map[(string)$e['parent']] : $newRootParent;
    $e['children'] = array_values(array_map(function ($c) use ($map) { return $map[(string)$c] ?? $c; }, $e['children'] ?? []));
  }
  return $els;
}

/** Copy of Beaver Builder nodes with fresh ids; root nodes are positioned after $offset. */
function scmcp_b_beaver_reid(array $nodes, $offset = 0) {
  $map = [];
  foreach ($nodes as $nid => $n) $map[(string)$nid] = substr(md5(uniqid('', true) . mt_rand()), 0, 13);
  $out = [];
  foreach ($nodes as $nid => $n) {
    $n = clone (object)$n;
    $n->node = $map[(string)$nid];
    $p = (string)($n->parent ?? '');
    $n->parent = isset($map[$p]) ? $map[$p] : null;
    if ($n->parent === null) $n->position = (int)$n->position + $offset;
    $out[$n->node] = $n;
  }
  return $out;
}

/* ------------------------------------------- building new sections from a spec */

/**
 * Widget spec (same for every builder):
 *   {type: heading, text, level}  {type: text, html}  {type: image, url|media_id, alt}  {type: button, text, url}
 *   {type: html, html}  {type: spacer, height}  {type: divider}  {type: video, url}  {type: shortcode, code}
 */
function scmcp_b_spec_norm(array $w) {
  $t = strtolower((string)($w['type'] ?? 'text'));
  $map = ['title' => 'heading', 'paragraph' => 'text', 'text-editor' => 'text', 'img' => 'image', 'photo' => 'image', 'btn' => 'button', 'code' => 'html', 'space' => 'spacer', 'separator' => 'divider', 'hr' => 'divider', 'embed' => 'video'];
  $t = $map[$t] ?? $t;
  if (!in_array($t, ['heading', 'text', 'image', 'button', 'html', 'spacer', 'divider', 'video', 'shortcode'], true)) scmcp_fail("Unknown widget type \"$t\". Use heading, text, image, button, html, spacer, divider, video or shortcode.");
  $w['type'] = $t;
  if ($t === 'image') {
    // Import into the media library unless it is already there (scmcp_sideload reuses existing items)
    if (empty($w['media_id']) && !empty($w['url']) && apply_filters('scmcp_sideload_builder_images', true)) {
      $w['media_id'] = scmcp_sideload($w['url'], (int)($GLOBALS['scmcp_builder_post'] ?? 0), '', (string)($w['alt'] ?? ''));
    }
    if (!empty($w['media_id'])) { $w['media_id'] = (int)$w['media_id']; $w['url'] = wp_get_attachment_url($w['media_id']) ?: ($w['url'] ?? ''); }
  }
  $w['level'] = max(1, min(6, (int)($w['level'] ?? 2)));
  $w['height'] = max(1, (int)($w['height'] ?? 40));
  return $w;
}

function scmcp_b_yt_id($url) { return preg_match('~(?:youtu\.be/|v=|embed/|shorts/)([\w-]{11})~', (string)$url, $m) ? $m[1] : ''; }

/** Build a native section for $builder containing the widgets. Returns native data (array of elements / nodes / string). */
function scmcp_b_build_section($builder, array $widgets) {
  $widgets = array_map('scmcp_b_spec_norm', $widgets);
  $e = function ($s) { return esc_attr((string)$s); };
  switch ($builder) {
    case 'elementor':
      $items = [];
      foreach ($widgets as $w) {
        switch ($w['type']) {
          case 'heading': $wt = 'heading'; $s = ['title' => (string)($w['text'] ?? ''), 'header_size' => 'h' . $w['level']]; break;
          case 'text': $wt = 'text-editor'; $s = ['editor' => (string)($w['html'] ?? $w['text'] ?? '')]; break;
          case 'image': $wt = 'image'; $s = ['image' => ['url' => (string)($w['url'] ?? ''), 'id' => (int)($w['media_id'] ?? 0), 'alt' => (string)($w['alt'] ?? '')]]; break;
          case 'button': $wt = 'button'; $s = ['text' => (string)($w['text'] ?? 'Learn more'), 'link' => ['url' => (string)($w['url'] ?? '#'), 'is_external' => '', 'nofollow' => '']]; break;
          case 'html': $wt = 'html'; $s = ['html' => (string)($w['html'] ?? '')]; break;
          case 'spacer': $wt = 'spacer'; $s = ['space' => ['unit' => 'px', 'size' => $w['height']]]; break;
          case 'divider': $wt = 'divider'; $s = []; break;
          case 'video': $wt = 'video'; $s = ['video_type' => 'youtube', 'youtube_url' => (string)($w['url'] ?? '')]; break;
          case 'shortcode': $wt = 'shortcode'; $s = ['shortcode' => (string)($w['code'] ?? '')]; break;
        }
        $items[] = ['id' => scmcp_b_eid(), 'elType' => 'widget', 'widgetType' => $wt, 'settings' => $s, 'elements' => [], 'isInner' => false];
      }
      $flex = class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->experiments) && \Elementor\Plugin::$instance->experiments->is_feature_active('container');
      if ($flex) return [['id' => scmcp_b_eid(), 'elType' => 'container', 'settings' => [], 'elements' => $items, 'isInner' => false]];
      return [['id' => scmcp_b_eid(), 'elType' => 'section', 'settings' => [], 'elements' => [['id' => scmcp_b_eid(), 'elType' => 'column', 'settings' => ['_column_size' => 100, '_inline_size' => null], 'elements' => $items, 'isInner' => false]], 'isInner' => false]];

    case 'bricks':
      $sec = scmcp_b_bid(); $con = scmcp_b_bid(); $els = []; $ids = [];
      foreach ($widgets as $w) {
        $id = scmcp_b_bid(); $ids[] = $id;
        switch ($w['type']) {
          case 'heading': $n = 'heading'; $s = ['text' => (string)($w['text'] ?? ''), 'tag' => 'h' . $w['level']]; break;
          case 'text': $n = 'text'; $s = ['text' => (string)($w['html'] ?? $w['text'] ?? '')]; break;
          case 'image': $n = 'image'; $s = ['image' => array_filter(['url' => (string)($w['url'] ?? ''), 'id' => (int)($w['media_id'] ?? 0), 'size' => 'large']), 'altText' => (string)($w['alt'] ?? '')]; break;
          case 'button': $n = 'button'; $s = ['text' => (string)($w['text'] ?? 'Learn more'), 'link' => ['type' => 'external', 'url' => (string)($w['url'] ?? '#')]]; break;
          case 'html': $n = 'code'; $s = ['code' => (string)($w['html'] ?? ''), 'executeCode' => true, 'noRender' => false]; break;
          case 'spacer': $n = 'div'; $s = ['_height' => $w['height'] . 'px']; break;
          case 'divider': $n = 'divider'; $s = []; break;
          case 'video': $n = 'video'; $s = ['videoType' => 'youtube', 'youTubeId' => scmcp_b_yt_id($w['url'] ?? '')]; break;
          case 'shortcode': $n = 'shortcode'; $s = ['shortcode' => (string)($w['code'] ?? '')]; break;
        }
        $els[] = ['id' => $id, 'name' => $n, 'parent' => $con, 'children' => [], 'settings' => $s];
      }
      return array_merge([['id' => $sec, 'name' => 'section', 'parent' => 0, 'children' => [$con], 'settings' => []], ['id' => $con, 'name' => 'container', 'parent' => $sec, 'children' => $ids, 'settings' => []]], $els);

    case 'wpbakery':
      $o = '';
      foreach ($widgets as $w) {
        switch ($w['type']) {
          case 'heading': $o .= '[vc_custom_heading text="' . $e($w['text'] ?? '') . '" font_container="tag:h' . $w['level'] . '|text_align:left" use_theme_fonts="yes"]'; break;
          case 'text': $o .= '[vc_column_text]' . ($w['html'] ?? $w['text'] ?? '') . '[/vc_column_text]'; break;
          case 'image': $o .= !empty($w['media_id']) ? '[vc_single_image image="' . (int)$w['media_id'] . '" img_size="large"]' : '[vc_single_image source="external_link" custom_src="' . $e($w['url'] ?? '') . '" external_img_size="large"]'; break;
          case 'button': $o .= '[vc_btn title="' . $e($w['text'] ?? 'Learn more') . '" link="url:' . rawurlencode((string)($w['url'] ?? '#')) . '|title:' . rawurlencode((string)($w['text'] ?? '')) . '"]'; break;
          case 'html': $o .= '[vc_raw_html]' . base64_encode(rawurlencode((string)($w['html'] ?? ''))) . '[/vc_raw_html]'; break;
          case 'spacer': $o .= '[vc_empty_space height="' . $w['height'] . 'px"]'; break;
          case 'divider': $o .= '[vc_separator]'; break;
          case 'video': $o .= '[vc_video link="' . $e($w['url'] ?? '') . '"]'; break;
          case 'shortcode': $o .= (string)($w['code'] ?? ''); break;
        }
      }
      return '[vc_row][vc_column]' . $o . '[/vc_column][/vc_row]';

    case 'divi':
      $o = '';
      foreach ($widgets as $w) {
        switch ($w['type']) {
          case 'heading': $o .= '[et_pb_text]<h' . $w['level'] . '>' . esc_html($w['text'] ?? '') . '</h' . $w['level'] . '>[/et_pb_text]'; break;
          case 'text': $o .= '[et_pb_text]' . ($w['html'] ?? $w['text'] ?? '') . '[/et_pb_text]'; break;
          case 'image': $o .= '[et_pb_image src="' . $e($w['url'] ?? '') . '" alt="' . $e($w['alt'] ?? '') . '"][/et_pb_image]'; break;
          case 'button': $o .= '[et_pb_button button_text="' . $e($w['text'] ?? 'Learn more') . '" button_url="' . $e($w['url'] ?? '#') . '"][/et_pb_button]'; break;
          case 'html': $o .= '[et_pb_code]' . ($w['html'] ?? '') . '[/et_pb_code]'; break;
          case 'spacer': $o .= '[et_pb_divider show_divider="off" height="' . $w['height'] . 'px"][/et_pb_divider]'; break;
          case 'divider': $o .= '[et_pb_divider][/et_pb_divider]'; break;
          case 'video': $o .= '[et_pb_video src="' . $e($w['url'] ?? '') . '"][/et_pb_video]'; break;
          case 'shortcode': $o .= '[et_pb_code]' . ($w['code'] ?? '') . '[/et_pb_code]'; break;
        }
      }
      return '[et_pb_section][et_pb_row][et_pb_column type="4_4"]' . $o . '[/et_pb_column][/et_pb_row][/et_pb_section]';

    case 'avada':
      $o = '';
      foreach ($widgets as $w) {
        switch ($w['type']) {
          case 'heading': $o .= '[fusion_title size="' . $w['level'] . '"]' . esc_html($w['text'] ?? '') . '[/fusion_title]'; break;
          case 'text': $o .= '[fusion_text]' . ($w['html'] ?? $w['text'] ?? '') . '[/fusion_text]'; break;
          case 'image': $o .= '[fusion_imageframe image_id="' . (int)($w['media_id'] ?? 0) . '" alt="' . $e($w['alt'] ?? '') . '"]' . esc_url($w['url'] ?? '') . '[/fusion_imageframe]'; break;
          case 'button': $o .= '[fusion_button link="' . $e($w['url'] ?? '#') . '"]' . esc_html($w['text'] ?? 'Learn more') . '[/fusion_button]'; break;
          case 'html': $o .= '[fusion_code]' . base64_encode((string)($w['html'] ?? '')) . '[/fusion_code]'; break;
          case 'spacer': $o .= '[fusion_separator style_type="none" top_margin="' . $w['height'] . 'px"][/fusion_separator]'; break;
          case 'divider': $o .= '[fusion_separator style_type="single solid"][/fusion_separator]'; break;
          case 'video': $o .= '[fusion_youtube id="' . $e(scmcp_b_yt_id($w['url'] ?? '')) . '"][/fusion_youtube]'; break;
          case 'shortcode': $o .= (string)($w['code'] ?? ''); break;
        }
      }
      return '[fusion_builder_container][fusion_builder_row][fusion_builder_column type="1_1"]' . $o . '[/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]';

    case 'gutenberg':
    case 'classic':
      $o = '';
      foreach ($widgets as $w) {
        switch ($w['type']) {
          case 'heading': $o .= '<!-- wp:heading' . ($w['level'] !== 2 ? ' {"level":' . $w['level'] . '}' : '') . ' --><h' . $w['level'] . ' class="wp-block-heading">' . esc_html($w['text'] ?? '') . '</h' . $w['level'] . '><!-- /wp:heading -->'; break;
          case 'text': $html = (string)($w['html'] ?? $w['text'] ?? ''); $o .= preg_match('/^\s*<(p|ul|ol|h\d|div|table|blockquote)/i', $html) ? '<!-- wp:html -->' . $html . '<!-- /wp:html -->' : '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->'; break;
          case 'image': $o .= '<!-- wp:image' . (!empty($w['media_id']) ? ' {"id":' . (int)$w['media_id'] . ',"sizeSlug":"large"}' : '') . ' --><figure class="wp-block-image size-large"><img src="' . esc_url(!empty($w['media_id']) ? (wp_get_attachment_image_url($w['media_id'], 'large') ?: $w['url']) : ($w['url'] ?? '')) . '" alt="' . $e($w['alt'] ?? '') . '"' . (!empty($w['media_id']) ? ' class="wp-image-' . (int)$w['media_id'] . '"' : '') . '/></figure><!-- /wp:image -->'; break;
          case 'button': $o .= '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url($w['url'] ?? '#') . '">' . esc_html($w['text'] ?? 'Learn more') . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'; break;
          case 'html': $o .= '<!-- wp:html -->' . ($w['html'] ?? '') . '<!-- /wp:html -->'; break;
          case 'spacer': $o .= '<!-- wp:spacer {"height":"' . $w['height'] . 'px"} --><div style="height:' . $w['height'] . 'px" aria-hidden="true" class="wp-block-spacer"></div><!-- /wp:spacer -->'; break;
          case 'divider': $o .= '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->'; break;
          case 'video': $u = esc_url($w['url'] ?? ''); $o .= '<!-- wp:embed {"url":"' . $u . '","type":"video","providerNameSlug":"youtube","responsive":true} --><figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . "\n" . $u . "\n" . '</div></figure><!-- /wp:embed -->'; break;
          case 'shortcode': $o .= '<!-- wp:shortcode -->' . ($w['code'] ?? '') . '<!-- /wp:shortcode -->'; break;
        }
        $o .= "\n\n";
      }
      return $o;
  }
  scmcp_fail(SCMCP_BUILDERS[$builder] . ' sections cannot be created automatically. Use builder_templates to apply a saved template, or build the layout in its editor and then edit text here.');
}

/** Insert native content into a doc. $where: start|end|before|after (with $ref element id). */
function scmcp_b_insert(array &$doc, $native, $where, $ref) {
  $where = in_array($where, ['start', 'end', 'before', 'after'], true) ? $where : 'end';
  if (($where === 'before' || $where === 'after') && !$ref) scmcp_fail('Give "element" when inserting before/after an element.');
  switch ($doc['family']) {
    case 'tree':
      if ($doc['builder'] === 'oxygen') scmcp_fail('Adding sections to Oxygen pages is not supported. Use the Oxygen editor.');
      if ($ref) { $list = &scmcp_b_locate($doc, $ref, $idx); array_splice($list, $where === 'before' ? $idx : $idx + 1, 0, $native); }
      elseif ($where === 'start') array_splice($doc['data'], 0, 0, $native);
      else foreach ($native as $n) $doc['data'][] = $n;
      return;
    case 'flat':
      if ($doc['builder'] === 'beaver') {
        $max = 0; foreach ($doc['data'] as $n) if (empty(((object)$n)->parent)) $max = max($max, (int)((object)$n)->position);
        foreach (scmcp_b_beaver_reid($native, $where === 'start' ? -1000 : $max + 1) as $k => $n) $doc['data'][$k] = $n;
        return;
      }
      $pos = count($doc['data']);
      if ($ref) {
        foreach ($doc['data'] as $i => $e) if ((string)$e['id'] === (string)$ref) { $pos = $where === 'before' ? $i : $i + 1; $refEl = $e; }
        if (!isset($refEl)) scmcp_fail("Element \"$ref\" not found.");
        if (!empty($refEl['parent'])) { // insert next to a nested element: attach new root(s) to the same parent
          foreach ($native as &$n) if (empty($n['parent'])) { $n['parent'] = $refEl['parent']; } unset($n);
          foreach ($doc['data'] as &$p) if ((string)$p['id'] === (string)$refEl['parent']) {
            $ci = array_search($refEl['id'], $p['children']); $newIds = array_column(array_filter($native, function ($n) use ($refEl) { return $n['parent'] === $refEl['parent']; }), 'id');
            array_splice($p['children'], $where === 'before' ? $ci : $ci + 1, 0, $newIds);
          } unset($p);
        }
      } elseif ($where === 'start') $pos = 0;
      array_splice($doc['data'], $pos, 0, $native);
      return;
    case 'blocks':
      $blocks = parse_blocks(is_string($native) ? $native : '');
      $blocks = array_values(array_filter($blocks, function ($b) { return $b['blockName'] || trim((string)$b['innerHTML']) !== ''; }));
      if ($ref) { $list = &scmcp_b_locate($doc, $ref, $idx); array_splice($list, $where === 'before' ? $idx : $idx + 1, 0, $blocks); }
      elseif ($where === 'start') array_splice($doc['data'], 0, 0, $blocks);
      else foreach ($blocks as $b) $doc['data'][] = $b;
      return;
    default:
      $nodes = scmcp_sc_parse((string)$native);
      if ($ref) { $list = &scmcp_b_locate($doc, $ref, $idx); array_splice($list, $where === 'before' ? $idx : $idx + 1, 0, $nodes); }
      elseif ($where === 'start') array_splice($doc['data'], 0, 0, $nodes);
      else foreach ($nodes as $n) $doc['data'][] = $n;
  }
}

/** remove | duplicate | move_up | move_down | hide | show */
function scmcp_b_element_action(array &$doc, $id, $action) {
  if ($doc['builder'] === 'oxygen') scmcp_fail('Oxygen pages support text changes only. Use the Oxygen editor for layout changes.');
  if ($doc['family'] === 'flat') {
    if ($doc['builder'] === 'bricks') {
      $by = []; foreach ($doc['data'] as $i => $e) $by[(string)$e['id']] = $i;
      if (!isset($by[(string)$id])) scmcp_fail("Element \"$id\" not found.");
      $el = $doc['data'][$by[(string)$id]];
      $desc = function ($eid) use (&$desc, $doc) { $o = [(string)$eid]; foreach ($doc['data'] as $e) if ((string)($e['parent'] ?? '') === (string)$eid && $e['parent']) $o = array_merge($o, $desc($e['id'])); return $o; };
      $sibs = function () use (&$doc, $el) { if (empty($el['parent'])) return null; foreach ($doc['data'] as $i => $e) if ((string)$e['id'] === (string)$el['parent']) return $i; return null; };
      switch ($action) {
        case 'remove':
          $kill = $desc($id);
          $doc['data'] = array_values(array_filter($doc['data'], function ($e) use ($kill) { return !in_array((string)$e['id'], $kill, true); }));
          foreach ($doc['data'] as &$e) if (!empty($e['children'])) $e['children'] = array_values(array_diff($e['children'], [$id])); unset($e);
          return;
        case 'duplicate':
          $ids = $desc($id);
          $copy = scmcp_b_bricks_reid(array_values(array_filter($doc['data'], function ($e) use ($ids) { return in_array((string)$e['id'], $ids, true); })), $el['parent'] ?? 0);
          $newRoot = $copy[0]['id'];
          $pi = $sibs();
          if ($pi !== null) { $ci = array_search($id, $doc['data'][$pi]['children']); array_splice($doc['data'][$pi]['children'], $ci + 1, 0, [$newRoot]); }
          array_splice($doc['data'], $by[(string)$id] + 1, 0, $copy);
          return;
        case 'move_up': case 'move_down':
          $pi = $sibs();
          if ($pi !== null) { $c = &$doc['data'][$pi]['children']; $ci = array_search($id, $c); $to = $action === 'move_up' ? $ci - 1 : $ci + 1; if (!isset($c[$to])) scmcp_fail('Already at the ' . ($action === 'move_up' ? 'top' : 'bottom') . '.'); [$c[$ci], $c[$to]] = [$c[$to], $c[$ci]]; return; }
          $roots = array_keys(array_filter($doc['data'], function ($e) { return empty($e['parent']); }));
          $ri = array_search($by[(string)$id], $roots); $to = $action === 'move_up' ? $ri - 1 : $ri + 1;
          if (!isset($roots[$to])) scmcp_fail('Already at the ' . ($action === 'move_up' ? 'top' : 'bottom') . '.');
          [$doc['data'][$roots[$ri]], $doc['data'][$roots[$to]]] = [$doc['data'][$roots[$to]], $doc['data'][$roots[$ri]]];
          return;
      }
      scmcp_fail('Hide/show is not available for Bricks here; use remove, or set a CSS class in its settings.');
    }
    // Beaver Builder
    if (!isset($doc['data'][$id])) scmcp_fail("Element \"$id\" not found.");
    $desc = function ($nid) use (&$desc, $doc) { $o = [(string)$nid]; foreach ($doc['data'] as $k => $n) if ((string)(((object)$n)->parent ?? '') === (string)$nid) $o = array_merge($o, $desc($k)); return $o; };
    switch ($action) {
      case 'remove': foreach ($desc($id) as $k) unset($doc['data'][$k]); return;
      case 'hide': case 'show': $doc['data'][$id]->settings->visibility_display = $action === 'hide' ? '0' : ''; return;
      case 'duplicate':
        $sub = []; foreach ($desc($id) as $k) $sub[$k] = $doc['data'][$k];
        $parent = $doc['data'][$id]->parent;
        $copy = scmcp_b_beaver_reid($sub);
        foreach ($copy as $n) if ($n->parent === null) { $n->parent = $parent; $n->position = (int)$doc['data'][$id]->position + 1; }
        foreach ($doc['data'] as $n) if ($n->parent === $parent && (int)$n->position > (int)$doc['data'][$id]->position) $n->position++;
        $doc['data'] += $copy;
        return;
      case 'move_up': case 'move_down':
        $me = $doc['data'][$id]; $sib = null;
        foreach ($doc['data'] as $n) if ($n->parent === $me->parent && $n !== $me && ($action === 'move_up' ? $n->position < $me->position && (!$sib || $n->position > $sib->position) : $n->position > $me->position && (!$sib || $n->position < $sib->position))) $sib = $n;
        if (!$sib) scmcp_fail('Already at the ' . ($action === 'move_up' ? 'top' : 'bottom') . '.');
        [$me->position, $sib->position] = [$sib->position, $me->position];
        return;
    }
    scmcp_fail("Unknown action $action");
  }

  $list = &scmcp_b_locate($doc, $id, $idx);
  switch ($action) {
    case 'remove': array_splice($list, $idx, 1); return;
    case 'duplicate':
      $copy = $list[$idx];
      if ($doc['family'] === 'tree') $copy = scmcp_b_reid([$copy], $doc['kids'])[0];
      array_splice($list, $idx + 1, 0, [$copy]); return;
    case 'move_up': case 'move_down':
      $step = $action === 'move_up' ? -1 : 1; $to = $idx + $step;
      if ($doc['family'] === 'shortcode') while (isset($list[$to]) && isset($list[$to]['text']) && trim($list[$to]['text']) === '') $to += $step;
      if (!isset($list[$to])) scmcp_fail('Already at the ' . ($action === 'move_up' ? 'top' : 'bottom') . '.');
      [$list[$idx], $list[$to]] = [$list[$to], $list[$idx]]; return;
    case 'hide': case 'show':
      $on = $action === 'hide';
      if ($doc['builder'] === 'elementor') {
        if (!is_array($list[$idx]['settings'])) $list[$idx]['settings'] = (array)$list[$idx]['settings'];
        foreach (['desktop', 'tablet', 'mobile'] as $d) { if ($on) $list[$idx]['settings']['hide_' . $d] = 'hidden-' . $d; else unset($list[$idx]['settings']['hide_' . $d]); }
        return;
      }
      if ($doc['family'] === 'shortcode' && !isset($list[$idx]['text'])) {
        if ($doc['builder'] === 'wpbakery') { if ($on) $list[$idx]['attrs']['disable_element'] = 'yes'; else unset($list[$idx]['attrs']['disable_element']); }
        elseif ($doc['builder'] === 'divi') { if ($on) $list[$idx]['attrs']['disabled_on'] = 'on|on|on'; else unset($list[$idx]['attrs']['disabled_on']); }
        else scmcp_fail('Hide/show is supported for Elementor, WPBakery, Divi and Beaver Builder.');
        $list[$idx]['attrs_raw'] = scmcp_sc_attrs_string($list[$idx]['attrs']) . (!empty($list[$idx]['self']) ? ' /' : '');
        return;
      }
      scmcp_fail('Hide/show is supported for Elementor, WPBakery, Divi and Beaver Builder.');
  }
  scmcp_fail("Unknown action $action");
}

/** Replace text inside every string leaf of a structure. Returns count. */
function scmcp_b_replace_deep(&$v, $find, $repl, $ci) {
  $n = 0;
  if (is_string($v)) { $v = $ci ? str_ireplace($find, $repl, $v, $n) : str_replace($find, $repl, $v, $n); return $n; }
  if (is_array($v)) { foreach ($v as $k => &$x) $n += scmcp_b_replace_deep($x, $find, $repl, $ci); unset($x); return $n; }
  if (is_object($v)) { foreach (get_object_vars($v) as $k => $x) { $n += scmcp_b_replace_deep($x, $find, $repl, $ci); $v->$k = $x; } return $n; }
  return 0;
}
