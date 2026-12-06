<?php
if (!defined('ABSPATH')) exit;

/** Page builder tools: Elementor, WPBakery (Visual Composer), Divi, Beaver Builder, Bricks, Oxygen, Avada, Gutenberg. */

function scmcp_b_can($id) {
  if (!get_post($id)) scmcp_fail("Post $id not found.");
  if (!current_user_can('edit_post', $id)) scmcp_fail("You can't edit post $id.");
}

function scmcp_b_empty_doc($b) {
  switch ($b) {
    case 'elementor': return ['builder' => $b, 'family' => 'tree', 'kids' => 'elements', 'set' => 'settings', 'data' => []];
    case 'bricks': return ['builder' => $b, 'family' => 'flat', 'data' => []];
    case 'gutenberg': return ['builder' => $b, 'family' => 'blocks', 'data' => []];
    case 'wpbakery': case 'divi': case 'avada': case 'classic': return ['builder' => $b, 'family' => 'shortcode', 'data' => []];
  }
  scmcp_fail("Can't start a new $b layout here. Use builder_template_apply with a saved template.");
}

function scmcp_b_page_info($id, $doc) {
  return ['id' => (int)$id, 'title' => get_the_title($id), 'builder' => $doc['builder'], 'builder_name' => SCMCP_BUILDERS[$doc['builder']] ?? $doc['builder'], 'edit_link' => get_edit_post_link($id, 'raw'), 'view_link' => get_permalink($id)];
}

$B = ['module' => 'builders', 'cap' => 'edit_pages'];
$ID = ['type' => 'integer', 'description' => 'Post or page ID'];
$EL = ['type' => 'string', 'description' => 'Element id from builder_get (e.g. Elementor "3f2a9c1", Bricks "abcdef", shortcode "s:0.1.2", block "b:0.1")'];
$WIDGETS = ['type' => 'array', 'description' => 'Widgets for the new section, top to bottom. Each: {type: heading|text|image|button|html|spacer|divider|video|shortcode, text, level, html, url, media_id, alt, height, code}', 'items' => ['type' => 'object', 'properties' => [
  'type' => ['type' => 'string', 'enum' => ['heading', 'text', 'image', 'button', 'html', 'spacer', 'divider', 'video', 'shortcode']],
  'text' => ['type' => 'string'], 'level' => ['type' => 'integer'], 'html' => ['type' => 'string'], 'url' => ['type' => 'string'], 'media_id' => ['type' => 'integer'], 'alt' => ['type' => 'string'], 'height' => ['type' => 'integer'], 'code' => ['type' => 'string'],
], 'required' => ['type'], 'additionalProperties' => true]];

scmcp_tool($B + ['name' => 'builder_status', 'title' => 'Page builders on this site', 'mode' => 'read',
  'desc' => 'Which page builders are installed (Elementor, WPBakery/Visual Composer, Divi, Beaver Builder, Bricks, Oxygen, Avada, Gutenberg), their versions, and how many pages/posts use each. Pass id to see which builder one page uses.',
  'props' => ['id' => $ID],
  'run' => function ($a) {
    if (!empty($a['id'])) { $id = (int)$a['id']; scmcp_b_can($id); $doc = scmcp_b_load($id); return scmcp_b_page_info($id, $doc) + ['elements' => count(scmcp_b_outline($doc))]; }
    global $wpdb;
    $types = "'" . implode("','", array_map('esc_sql', array_values(get_post_types(['public' => true])))) . "'";
    $base = "FROM {$wpdb->posts} p WHERE p.post_type IN ($types) AND p.post_status IN ('publish','draft','private','future')";
    $meta = function ($k, $v = null) use ($wpdb, $types) { return (int)$wpdb->get_var("SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID WHERE p.post_type IN ($types) AND p.post_status IN ('publish','draft','private','future') AND m.meta_key='" . esc_sql($k) . "'" . ($v !== null ? " AND m.meta_value='" . esc_sql($v) . "'" : '')); };
    $like = function ($s) use ($wpdb, $base) { return (int)$wpdb->get_var("SELECT COUNT(*) $base AND p.post_content LIKE '%" . esc_sql($wpdb->esc_like($s)) . "%'"); };
    $usage = ['elementor' => $meta('_elementor_edit_mode', 'builder'), 'bricks' => $meta(scmcp_b_bricks_key()), 'beaver' => $meta('_fl_builder_enabled', '1'), 'oxygen' => $meta('ct_builder_json') ?: $meta('ct_builder_shortcodes'),
      'wpbakery' => $like('[vc_row'), 'divi' => $like('[et_pb_section'), 'avada' => $like('[fusion_builder_container'), 'gutenberg' => $like('<!-- wp:')];
    $out = [];
    foreach (scmcp_b_installed() as $k => $v) $out[] = ['builder' => $k, 'name' => SCMCP_BUILDERS[$k], 'version' => $v, 'pages_using' => $usage[$k] ?? 0];
    foreach ($usage as $k => $n) if ($n && !isset(scmcp_b_installed()[$k])) $out[] = ['builder' => $k, 'name' => SCMCP_BUILDERS[$k], 'version' => 'NOT INSTALLED/ACTIVE', 'pages_using' => $n, 'note' => 'Pages still contain this builder\'s layout but the builder is inactive, so they may look broken.'];
    $r = ['builders' => $out];
    if (defined('ELEMENTOR_VERSION')) $r['elementor'] = ['active_kit' => (int)get_option('elementor_active_kit'), 'flexbox_containers' => class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->experiments) && \Elementor\Plugin::$instance->experiments->is_feature_active('container')];
    return $r;
  }]);

scmcp_tool($B + ['name' => 'builder_get', 'title' => 'Read a page builder layout', 'mode' => 'read', 'req' => ['id'],
  'desc' => 'Reads any page made with Elementor, WPBakery, Divi, Beaver Builder, Bricks, Oxygen, Avada or the block editor and returns its layout as a list of elements: id, type (heading, text-editor, button, vc_column_text, et_pb_text…), depth and the editable texts with their setting paths. view=outline (short texts), texts (full texts), element (all settings of one element), raw (native data). Use the ids and paths with builder_update.',
  'props' => ['id' => $ID, 'view' => ['type' => 'string', 'enum' => ['outline', 'texts', 'element', 'raw'], 'description' => 'Default outline'], 'element' => $EL],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $doc = scmcp_b_load($id);
    $view = scmcp_arg($a, 'view', !empty($a['element']) ? 'element' : 'outline');
    $info = scmcp_b_page_info($id, $doc);
    if ($view === 'raw') return $info + ['data' => $doc['family'] === 'shortcode' || $doc['family'] === 'blocks' ? get_post_field('post_content', $id) : $doc['data']];
    if ($view === 'element') {
      $eid = (string)scmcp_arg($a, 'element', '');
      if ($eid === '') scmcp_fail('Give "element".');
      if ($doc['family'] === 'tree' || $doc['family'] === 'blocks' || $doc['family'] === 'shortcode') { $list = &scmcp_b_locate($doc, $eid, $i); return $info + ['element' => $list[$i]]; }
      if ($doc['builder'] === 'bricks') { foreach ($doc['data'] as $e) if ((string)$e['id'] === $eid) return $info + ['element' => $e]; scmcp_fail("Element $eid not found."); }
      if (!isset($doc['data'][$eid])) scmcp_fail("Element $eid not found.");
      return $info + ['element' => $doc['data'][$eid]];
    }
    $rows = scmcp_b_outline($doc, $view === 'texts');
    $r = $info + ['element_count' => count($rows), 'elements' => $rows, 'how_to_edit' => 'builder_update {id, element, set: {"<path from texts>": "new value"}}. Add sections with builder_add_section; move/duplicate/hide/remove with builder_element.'];
    if ($doc['builder'] === 'elementor') { $ps = get_post_meta($id, '_elementor_page_settings', true); if ($ps) $r['page_settings'] = $ps; }
    return $r;
  }]);

scmcp_tool($B + ['name' => 'builder_update', 'title' => 'Edit page builder elements', 'mode' => 'write', 'req' => ['id', 'element', 'set'],
  'desc' => 'Changes settings of one element on a page builder layout: headings, text, buttons (text and link), images (url/id/alt), colors, spacing or any setting path. set = {"path": value}, e.g. Elementor heading {"title": "New headline"}, button {"text": "Book now", "link.url": "https://…"}, image {"image.url": "…", "image.id": 123}; WPBakery/Divi {"content": "<p>…</p>"} or {"attrs.button_text": "…"}; blocks {"html": "<p>…</p>"}. Use element="page" for Elementor page settings (e.g. {"hide_title": "yes"}). A backup is saved first.',
  'props' => ['id' => $ID, 'element' => $EL, 'set' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Setting path → new value']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $set = (array)$a['set'];
    if (!$set) scmcp_fail('Nothing to change: "set" is empty.');
    if ($a['element'] === 'page') {
      if (scmcp_b_detect($id) !== 'elementor') scmcp_fail('element "page" is only for Elementor page settings.');
      scmcp_b_backup($id, 'Before changing Elementor page settings');
      $ps = get_post_meta($id, '_elementor_page_settings', true); $ps = is_array($ps) ? $ps : [];
      foreach ($set as $p => $v) scmcp_b_set($ps, $p, $v);
      update_post_meta($id, '_elementor_page_settings', wp_slash($ps));
      scmcp_b_after_save($id, 'elementor');
      return ['updated' => array_keys($set), 'page_settings' => $ps];
    }
    $doc = scmcp_b_load($id);
    $changed = scmcp_b_update_element($doc, (string)$a['element'], $set);
    scmcp_b_save($id, $doc, 'builder_update ' . $a['element']);
    return scmcp_b_page_info($id, $doc) + ['element' => $a['element'], 'changed' => $changed, 'backup' => 'saved (builder_backups to list, builder_restore to undo)'];
  }]);

scmcp_tool($B + ['name' => 'builder_add_section', 'title' => 'Add a section to a page builder layout', 'mode' => 'write', 'req' => ['id'],
  'desc' => 'Adds a new section to a page in its own builder (Elementor section/container, Bricks section, WPBakery row, Divi section, Avada container, or blocks) built from simple widgets: heading, text, image, button, html, spacer, divider, video, shortcode. Place it at the start, end, or before/after an element. For an empty page, choose the builder. Advanced: pass raw native data instead of widgets (Elementor/Bricks JSON array, shortcodes, or block markup).',
  'props' => ['id' => $ID, 'widgets' => $WIDGETS, 'position' => ['type' => 'string', 'enum' => ['start', 'end', 'before', 'after'], 'description' => 'Default end'], 'element' => $EL,
    'builder' => ['type' => 'string', 'enum' => ['elementor', 'bricks', 'wpbakery', 'divi', 'avada', 'gutenberg'], 'description' => 'Only for a page that has no layout yet (or with convert=true)'],
    'convert' => ['type' => 'boolean', 'description' => 'Switch a page that already has content to the chosen builder (the old content is hidden; needs confirm)'], 'confirm' => ['type' => 'boolean'],
    'raw' => ['type' => ['string', 'array'], 'description' => 'Native data instead of widgets']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $GLOBALS['scmcp_builder_post'] = $id; // images get attached to this page
    $want = scmcp_arg($a, 'builder');
    $current = scmcp_b_detect($id);
    $empty = trim(wp_strip_all_tags((string)get_post_field('post_content', $id))) === '' && $current !== 'elementor' && $current !== 'bricks' && $current !== 'beaver' && $current !== 'oxygen';
    if ($want && $want !== $current) {
      if (!$empty && !scmcp_bool($a, 'convert')) scmcp_fail("This page is built with " . (SCMCP_BUILDERS[$current] ?? $current) . ". Add sections in that builder, or pass convert=true to switch it to $want (its current content will no longer show).");
      if (!$empty) scmcp_require_confirm($a, "switch page $id from $current to $want; the current layout will stop showing (a backup is kept)");
      $doc = scmcp_b_empty_doc($want);
    } else $doc = scmcp_b_load($id);
    if (isset($a['raw']) && $a['raw'] !== '') {
      $native = $a['raw'];
      if (is_string($native) && in_array($doc['builder'], ['elementor', 'bricks'], true)) { $native = json_decode($native, true); if (!is_array($native)) scmcp_fail('raw must be a JSON array of elements for ' . $doc['builder'] . '.'); }
      if ($doc['builder'] === 'elementor') $native = scmcp_b_reid(isset($native['id']) ? [$native] : $native);
      if ($doc['builder'] === 'bricks') $native = scmcp_b_bricks_reid($native);
    } else {
      if (empty($a['widgets']) || !is_array($a['widgets'])) scmcp_fail('Give "widgets" (or raw).');
      $native = scmcp_b_build_section($doc['builder'], $a['widgets']);
    }
    $before = count(scmcp_b_outline($doc));
    scmcp_b_insert($doc, $native, scmcp_arg($a, 'position', 'end'), scmcp_arg($a, 'element'));
    scmcp_b_save($id, $doc, 'builder_add_section');
    $rows = scmcp_b_outline($doc);
    return scmcp_b_page_info($id, $doc) + ['added_elements' => count($rows) - $before, 'outline' => array_slice($rows, 0, 80)];
  }]);

scmcp_tool($B + ['name' => 'builder_element', 'title' => 'Move, duplicate, hide or remove an element', 'mode' => 'write', 'req' => ['id', 'element', 'action'],
  'desc' => 'Structure changes on a page builder layout: move_up, move_down, duplicate, hide, show, remove (remove needs confirm). Hide/show works for Elementor (all devices), WPBakery, Divi and Beaver Builder. A backup is saved first.',
  'props' => ['id' => $ID, 'element' => $EL, 'action' => ['type' => 'string', 'enum' => ['move_up', 'move_down', 'duplicate', 'hide', 'show', 'remove']], 'confirm' => ['type' => 'boolean']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    if ($a['action'] === 'remove') scmcp_require_confirm($a, "remove element {$a['element']} (and everything inside it) from page $id");
    $doc = scmcp_b_load($id);
    scmcp_b_element_action($doc, (string)$a['element'], $a['action']);
    scmcp_b_save($id, $doc, 'builder_element ' . $a['action'] . ' ' . $a['element']);
    return scmcp_b_page_info($id, $doc) + ['done' => $a['action'], 'element' => $a['element'], 'note' => 'Ids of path-based elements (s:/b:) may have changed; read the page again before the next edit.'];
  }]);

scmcp_tool($B + ['name' => 'builder_replace_text', 'title' => 'Find & replace text in builder pages', 'mode' => 'write', 'req' => ['find'],
  'desc' => 'Replaces text inside page builder layouts safely (inside Elementor/Bricks/Beaver/Oxygen data, not by editing raw JSON), e.g. a phone number, price, company name or URL. Works on one page (id), a list (ids) or every page built with a page builder (all=true). Runs as a preview (dry_run) unless dry_run=false; changing more than one page needs confirm.',
  'props' => ['find' => ['type' => 'string'], 'replace' => ['type' => 'string'], 'id' => $ID, 'ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'all' => ['type' => 'boolean', 'description' => 'Every post/page that has the text'],
    'case_insensitive' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean', 'description' => 'Default true'], 'confirm' => ['type' => 'boolean']],
  'run' => function ($a) {
    global $wpdb;
    $find = (string)$a['find']; $repl = (string)scmcp_arg($a, 'replace', '');
    if (strlen($find) < 2) scmcp_fail('"find" must be at least 2 characters.');
    $ci = scmcp_bool($a, 'case_insensitive'); $dry = scmcp_bool($a, 'dry_run', true);
    $ids = array_map('intval', array_merge(scmcp_list(scmcp_arg($a, 'ids', [])), !empty($a['id']) ? [(int)$a['id']] : []));
    if (scmcp_bool($a, 'all')) {
      $like = '%' . $wpdb->esc_like($find) . '%';
      $ids = array_merge($ids, array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key IN ('_elementor_data','_fl_builder_data','ct_builder_json','ct_builder_shortcodes',%s) WHERE p.post_status IN ('publish','draft','private','future') AND p.post_type NOT IN ('revision','nav_menu_item') AND (p.post_content LIKE %s OR m.meta_value LIKE %s) LIMIT 500", scmcp_b_bricks_key(), $like, $like))));
      // Elementor stores slashes escaped in JSON: also find matches of the JSON-escaped text
      $esc = trim(wp_json_encode($find), '"');
      if ($esc !== $find) $ids = array_merge($ids, array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_elementor_data' AND meta_value LIKE %s LIMIT 500", '%' . $wpdb->esc_like($esc) . '%'))));
    }
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) scmcp_fail('Give id, ids or all=true.');
    if (!$dry && count($ids) > 1) scmcp_require_confirm($a, 'replace "' . $find . '" with "' . $repl . '" on ' . count($ids) . ' pages');
    $report = []; $total = 0;
    foreach ($ids as $id) {
      if (!current_user_can('edit_post', $id)) continue;
      $doc = scmcp_b_load($id);
      $n = 0; $samples = [];
      if ($doc['family'] === 'shortcode' || $doc['family'] === 'blocks') {
        $c = (string)get_post_field('post_content', $id); $c2 = $c;
        $n = scmcp_b_replace_deep($c2, $find, $repl, $ci);
        if ($n && !$dry) { scmcp_b_backup($id, 'builder_replace_text'); scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => $c2]), true)); scmcp_b_after_save($id, $doc['builder']); }
        $hay = $c;
      } else {
        $hay = wp_json_encode($doc['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $n = scmcp_b_replace_deep($doc['data'], $find, $repl, $ci);
        if ($doc['builder'] === 'oxygen') { $sc = (string)get_post_meta($id, 'ct_builder_shortcodes', true); $n2 = scmcp_b_replace_deep($sc, $find, $repl, $ci); if ($n2 && !$dry) update_post_meta($id, 'ct_builder_shortcodes', wp_slash($sc)); $n = max($n, $n2); }
        if ($n && !$dry) scmcp_b_save($id, $doc, 'builder_replace_text');
        // keep the plain post_content copy (used by search & SEO plugins) in step
        if ($n && !$dry && $doc['builder'] !== 'elementor') { $c = (string)get_post_field('post_content', $id); if (scmcp_b_replace_deep($c, $find, $repl, $ci)) scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => $c]), true)); }
      }
      if (!$n) continue;
      $off = 0;
      while (count($samples) < 3 && ($p = $ci ? stripos($hay, $find, $off) : strpos($hay, $find, $off)) !== false) { $samples[] = '…' . scmcp_b_snip(substr($hay, max(0, $p - 60), strlen($find) + 120), 200) . '…'; $off = $p + strlen($find); }
      $total += $n;
      $report[] = ['id' => $id, 'title' => get_the_title($id), 'builder' => $doc['builder'], 'matches' => $n, 'samples' => $samples];
    }
    return ['dry_run' => $dry, 'find' => $find, 'replace' => $repl, 'pages' => count($report), 'total_matches' => $total, 'results' => $report, 'next' => $dry ? ($total ? 'This was a preview. Show it to the user; call again with dry_run=false (and confirm=true when more than one page) to apply.' : 'No matches.') : 'Done. Backups were saved for every changed page.'];
  }]);

scmcp_tool($B + ['name' => 'builder_backups', 'title' => 'List layout backups of a page', 'mode' => 'read', 'req' => ['id'],
  'desc' => 'SiteChat saves the page layout before every builder change (last 5). Lists them with time, what changed and who made it. Restore with builder_restore.',
  'props' => ['id' => $ID],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $list = get_post_meta($id, '_scmcp_builder_backups', true);
    $out = [];
    foreach ((is_array($list) ? $list : []) as $i => $b) $out[] = ['backup' => $i, 'time_utc' => $b['time'], 'before' => $b['note'], 'by' => $b['by'], 'builder' => $b['builder']];
    return ['id' => $id, 'title' => get_the_title($id), 'backups' => $out, 'tip' => 'WordPress revisions (revisions tool) also keep older versions of the post content.'];
  }]);

scmcp_tool($B + ['name' => 'builder_restore', 'title' => 'Restore a layout backup', 'mode' => 'danger', 'req' => ['id', 'backup'],
  'desc' => 'Puts a page layout back to a backup from builder_backups (0 = most recent). The current layout is backed up first, so this can be undone too.',
  'props' => ['id' => $ID, 'backup' => ['type' => 'integer']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $snap = scmcp_b_restore($id, (int)$a['backup']);
    return ['restored' => true, 'id' => $id, 'to_state_before' => $snap['note'], 'from' => $snap['time'], 'view' => get_permalink($id)];
  }]);

/* ---------------------------------------------------------------- templates */

function scmcp_b_template_sources() {
  $src = [];
  if (defined('ELEMENTOR_VERSION')) $src['elementor'] = 'elementor_library';
  if (defined('BRICKS_VERSION') || post_type_exists('bricks_template')) $src['bricks'] = 'bricks_template';
  if (class_exists('FLBuilder') || post_type_exists('fl-builder-template')) $src['beaver'] = 'fl-builder-template';
  if (post_type_exists('et_pb_layout')) $src['divi'] = 'et_pb_layout';
  if (post_type_exists('fusion_template')) $src['avada'] = 'fusion_template';
  $src['gutenberg'] = 'wp_block';
  return $src;
}

scmcp_tool($B + ['name' => 'builder_templates', 'title' => 'List saved builder templates', 'mode' => 'read',
  'desc' => 'Lists saved templates and reusable layouts: Elementor library (pages, sections, headers, footers, popups), Bricks templates, Beaver Builder templates, Divi library, Avada library, WPBakery saved templates and block patterns (synced). Apply with builder_template_apply.',
  'props' => ['builder' => ['type' => 'string'], 'search' => ['type' => 'string']],
  'run' => function ($a) {
    $out = []; $only = scmcp_arg($a, 'builder');
    foreach (scmcp_b_template_sources() as $b => $pt) {
      if ($only && $only !== $b) continue;
      $q = get_posts(['post_type' => $pt, 'post_status' => ['publish', 'draft', 'private'], 'numberposts' => 200, 's' => (string)scmcp_arg($a, 'search', '')]);
      foreach ($q as $p) $out[] = ['template' => $p->ID, 'title' => $p->post_title, 'builder' => $b, 'type' => get_post_meta($p->ID, '_elementor_template_type', true) ?: get_post_meta($p->ID, '_bricks_template_type', true) ?: ($b === 'gutenberg' ? 'pattern' : 'layout'), 'modified' => $p->post_modified];
    }
    if ((!$only || $only === 'wpbakery') && defined('WPB_VC_VERSION')) foreach ((array)get_option('wpb_js_templates', []) as $k => $t) if (is_array($t)) $out[] = ['template' => 'vc:' . $k, 'title' => $t['name'] ?? $k, 'builder' => 'wpbakery', 'type' => 'saved template'];
    return ['templates' => $out, 'count' => count($out)];
  }]);

scmcp_tool($B + ['name' => 'builder_template_apply', 'title' => 'Apply a template to a page', 'mode' => 'write', 'req' => ['template', 'id'],
  'desc' => 'Inserts a saved template (from builder_templates) into a page: append (add to the end, default), prepend, or replace (whole layout; needs confirm). New element ids are generated. The page must use the same builder as the template, or be empty.',
  'props' => ['template' => ['type' => ['integer', 'string'], 'description' => 'Template id, or "vc:key" for WPBakery'], 'id' => $ID, 'mode' => ['type' => 'string', 'enum' => ['append', 'prepend', 'replace']], 'confirm' => ['type' => 'boolean']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $mode = scmcp_arg($a, 'mode', 'append');
    $tpl = (string)$a['template'];
    if (strpos($tpl, 'vc:') === 0) {
      $all = (array)get_option('wpb_js_templates', []); $k = substr($tpl, 3);
      if (empty($all[$k]['template'])) scmcp_fail('WPBakery template not found.');
      $tb = 'wpbakery'; $native = $all[$k]['template']; $tname = $all[$k]['name'] ?? $k;
    } else {
      $tp = get_post((int)$tpl);
      if (!$tp) scmcp_fail('Template not found.');
      $tb = array_search($tp->post_type, scmcp_b_template_sources(), true);
      if (!$tb) scmcp_fail('That post is not a builder template.');
      $tname = $tp->post_title;
      switch ($tb) {
        case 'elementor': $raw = get_post_meta($tp->ID, '_elementor_data', true); $native = scmcp_b_reid(is_array($raw) ? $raw : (json_decode((string)$raw, true) ?: [])); break;
        case 'bricks': $native = scmcp_b_bricks_reid(array_values((array)get_post_meta($tp->ID, scmcp_b_bricks_key(), true))); break;
        case 'beaver': $native = (array)get_post_meta($tp->ID, '_fl_builder_data', true); break;
        case 'gutenberg': $tb = 'gutenberg'; $native = '<!-- wp:block {"ref":' . (int)$tp->ID . '} /-->'; break;
        default: $native = $tp->post_content;
      }
    }
    $current = scmcp_b_detect($id);
    $emptyPage = trim(wp_strip_all_tags((string)get_post_field('post_content', $id))) === '' && !in_array($current, ['elementor', 'bricks', 'beaver', 'oxygen'], true);
    $compatible = $current === $tb || ($tb === 'gutenberg' && $current === 'classic') || ($current === 'classic' && in_array($tb, ['wpbakery', 'divi', 'avada'], true));
    if ($mode === 'replace') scmcp_require_confirm($a, "replace the whole layout of page $id with template \"$tname\" (a backup is kept)");
    if (!$compatible && !$emptyPage && $mode !== 'replace') scmcp_fail("Template is for " . SCMCP_BUILDERS[$tb] . " but the page uses " . (SCMCP_BUILDERS[$current] ?? $current) . ". Use mode=replace to switch the page, or pick a matching template.");
    $doc = ($mode === 'replace' || $emptyPage) ? ($tb === 'beaver' ? ['builder' => 'beaver', 'family' => 'flat', 'data' => []] : scmcp_b_empty_doc($tb)) : scmcp_b_load($id);
    scmcp_b_insert($doc, $native, $mode === 'prepend' ? 'start' : 'end', null);
    scmcp_b_save($id, $doc, "template \"$tname\" ($mode)");
    return scmcp_b_page_info($id, $doc) + ['applied' => $tname, 'mode' => $mode, 'elements_now' => count(scmcp_b_outline($doc))];
  }]);

scmcp_tool($B + ['name' => 'builder_template_save', 'title' => 'Save a page as a template', 'mode' => 'write', 'req' => ['id', 'title'],
  'desc' => 'Saves the current layout of a page as a reusable template in its builder\'s library (Elementor, Bricks, Beaver Builder, Divi, Avada, WPBakery, or a synced block pattern).',
  'props' => ['id' => $ID, 'title' => ['type' => 'string']],
  'run' => function ($a) {
    $id = (int)$a['id']; scmcp_b_can($id);
    $b = scmcp_b_detect($id); $title = sanitize_text_field($a['title']);
    $new = function ($pt, $content = '') use ($title) { return scmcp_wp(wp_insert_post(wp_slash(['post_type' => $pt, 'post_title' => $title, 'post_status' => 'publish', 'post_content' => $content]), true)); };
    switch ($b) {
      case 'elementor':
        $t = $new('elementor_library');
        update_post_meta($t, '_elementor_data', wp_slash(get_post_meta($id, '_elementor_data', true)));
        update_post_meta($t, '_elementor_edit_mode', 'builder'); update_post_meta($t, '_elementor_template_type', 'page');
        if (taxonomy_exists('elementor_library_type')) wp_set_object_terms($t, 'page', 'elementor_library_type');
        break;
      case 'bricks': $t = $new('bricks_template'); update_post_meta($t, scmcp_b_bricks_key(), scmcp_slash_deep(get_post_meta($id, scmcp_b_bricks_key(), true))); update_post_meta($t, '_bricks_template_type', 'content'); break;
      case 'beaver': $t = $new('fl-builder-template'); $d = get_post_meta($id, '_fl_builder_data', true); update_post_meta($t, '_fl_builder_data', scmcp_slash_deep($d)); update_post_meta($t, '_fl_builder_draft', scmcp_slash_deep($d)); update_post_meta($t, '_fl_builder_enabled', 1); if (taxonomy_exists('fl-builder-template-type')) wp_set_object_terms($t, 'layout', 'fl-builder-template-type'); break;
      case 'divi': $t = $new('et_pb_layout', get_post_field('post_content', $id)); update_post_meta($t, '_et_pb_predefined_layout', 'off'); if (taxonomy_exists('layout_type')) wp_set_object_terms($t, 'layout', 'layout_type'); break;
      case 'avada': $t = $new('fusion_template', get_post_field('post_content', $id)); break;
      case 'wpbakery':
        $all = (array)get_option('wpb_js_templates', []); $k = sanitize_title($title) . '_' . time();
        $all[$k] = ['name' => $title, 'template' => get_post_field('post_content', $id)];
        update_option('wpb_js_templates', $all, false);
        return ['saved' => 'vc:' . $k, 'builder' => $b];
      case 'oxygen': scmcp_fail('Save Oxygen templates from the Oxygen editor.');
      default: $t = $new('wp_block', get_post_field('post_content', $id));
    }
    return ['saved' => $t, 'builder' => $b, 'title' => $title];
  }]);

/* ------------------------------------------------------- global design */

function scmcp_b_style_targets() {
  $t = [];
  if (defined('ELEMENTOR_VERSION') && get_option('elementor_active_kit')) $t['elementor'] = 'Elementor Site Settings (kit): colors, fonts, buttons, layout';
  if (defined('BRICKS_VERSION') || get_option('bricks_global_settings')) $t['bricks'] = 'Bricks: color palette (palette.*), global settings (settings.*), theme styles (theme_styles.*)';
  if (get_option('et_divi')) $t['divi'] = 'Divi Theme Options: accent color, fonts, header/footer colors';
  if (function_exists('wp_get_global_styles') && wp_is_block_theme()) $t['gutenberg'] = 'Block theme Global Styles (theme.json user styles): settings.* and styles.*';
  return $t;
}

function scmcp_b_style_load($b) {
  switch ($b) {
    case 'elementor': $k = (int)get_option('elementor_active_kit'); $s = get_post_meta($k, '_elementor_page_settings', true); return is_array($s) ? $s : [];
    case 'bricks': return ['palette' => get_option('bricks_color_palette', []), 'settings' => get_option('bricks_global_settings', []), 'theme_styles' => get_option('bricks_theme_styles', [])];
    case 'divi': return (array)get_option('et_divi', []);
    case 'gutenberg':
      if (!class_exists('WP_Theme_JSON_Resolver')) scmcp_fail('Global styles need WordPress 5.9+.');
      $pid = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
      $j = json_decode((string)get_post_field('post_content', $pid), true);
      return is_array($j) ? $j : ['version' => 2, 'isGlobalStylesUserThemeJSON' => true];
  }
  scmcp_fail("No global design settings for \"$b\" here. Available: " . implode(', ', array_keys(scmcp_b_style_targets())));
}

scmcp_tool(['module' => 'builders', 'cap' => 'edit_theme_options', 'name' => 'builder_styles_get', 'title' => 'Read global design settings', 'mode' => 'read',
  'desc' => 'Reads site-wide design settings: Elementor Site Settings (global colors, global fonts, buttons, layout), Bricks palette/settings, Divi theme options, or block-theme Global Styles. Without "key" returns the colors and fonts plus a list of other setting names.',
  'props' => ['builder' => ['type' => 'string', 'enum' => ['elementor', 'bricks', 'divi', 'gutenberg']], 'key' => ['type' => 'string', 'description' => 'One setting (dotted path) to read in full']],
  'run' => function ($a) {
    $targets = scmcp_b_style_targets();
    $b = scmcp_arg($a, 'builder', key($targets));
    if (!$b) scmcp_fail('No supported global design settings found on this site.');
    $s = scmcp_b_style_load($b);
    if (!empty($a['key'])) { $v = $s; foreach (explode('.', $a['key']) as $k) $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null; return ['builder' => $b, 'key' => $a['key'], 'value' => $v]; }
    if ($b === 'elementor') return ['builder' => $b, 'kit' => (int)get_option('elementor_active_kit'), 'system_colors' => $s['system_colors'] ?? [], 'custom_colors' => $s['custom_colors'] ?? [], 'system_typography' => $s['system_typography'] ?? [], 'custom_typography' => $s['custom_typography'] ?? [], 'other_settings' => array_values(array_diff(array_keys($s), ['system_colors', 'custom_colors', 'system_typography', 'custom_typography'])), 'available' => $targets,
      'how_to_change' => 'builder_styles_update {builder:"elementor", set: {"system_colors.0.color": "#7C3AED"}} — system colors: 0 Primary, 1 Secondary, 2 Text, 3 Accent.'];
    if ($b === 'divi') { $o = []; foreach ($s as $k => $v) if (is_scalar($v) && preg_match('/color|font|accent|header|footer|menu|button|body|link/i', $k)) $o[$k] = $v; return ['builder' => $b, 'settings' => $o, 'available' => $targets]; }
    if ($b === 'gutenberg') return ['builder' => $b, 'user_styles' => $s, 'theme_palette' => function_exists('wp_get_global_settings') ? wp_get_global_settings(['color', 'palette']) : null, 'available' => $targets];
    return ['builder' => $b, 'settings' => $s, 'available' => $targets];
  }]);

scmcp_tool(['module' => 'builders', 'cap' => 'edit_theme_options', 'name' => 'builder_styles_update', 'title' => 'Change global design settings', 'mode' => 'write', 'req' => ['builder', 'set'],
  'desc' => 'Changes site-wide design settings (affects every page): Elementor global colors/fonts/buttons, Bricks palette/settings, Divi theme options, or block-theme Global Styles. set = {"path": value}. Needs confirm. Builder CSS and page caches are cleared afterwards.',
  'props' => ['builder' => ['type' => 'string', 'enum' => ['elementor', 'bricks', 'divi', 'gutenberg']], 'set' => ['type' => 'object', 'additionalProperties' => true], 'confirm' => ['type' => 'boolean']],
  'run' => function ($a) {
    $b = $a['builder']; $set = (array)$a['set'];
    if (!$set) scmcp_fail('"set" is empty.');
    scmcp_require_confirm($a, 'change site-wide design settings (' . implode(', ', array_keys($set)) . ') for every page');
    $s = scmcp_b_style_load($b);
    $old = [];
    foreach ($set as $p => $v) { $cur = $s; foreach (explode('.', $p) as $k) $cur = is_array($cur) && array_key_exists($k, $cur) ? $cur[$k] : null; $old[$p] = $cur; scmcp_b_set($s, $p, $v); }
    update_option('scmcp_styles_undo_' . $b, ['time' => gmdate('c'), 'old' => $old], false);
    switch ($b) {
      case 'elementor': update_post_meta((int)get_option('elementor_active_kit'), '_elementor_page_settings', wp_slash($s)); break;
      case 'bricks': update_option('bricks_color_palette', $s['palette']); update_option('bricks_global_settings', $s['settings']); update_option('bricks_theme_styles', $s['theme_styles']); break;
      case 'divi': update_option('et_divi', $s); break;
      case 'gutenberg':
        $pid = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
        $s['isGlobalStylesUserThemeJSON'] = true; $s['version'] = $s['version'] ?? 2;
        scmcp_wp(wp_update_post(wp_slash(['ID' => $pid, 'post_content' => wp_json_encode($s)]), true));
        if (function_exists('wp_clean_theme_json_cache')) wp_clean_theme_json_cache();
        break;
    }
    $cleared = scmcp_b_after_save(0);
    return ['builder' => $b, 'changed' => $old ? array_keys($set) : [], 'previous_values' => $old, 'cleared' => $cleared, 'undo' => 'Call again with set = previous_values to undo.'];
  }]);

scmcp_tool(['module' => 'builders', 'cap' => 'edit_theme_options', 'name' => 'builder_regenerate_css', 'title' => 'Regenerate page builder CSS', 'mode' => 'write',
  'desc' => 'Clears and regenerates page builder CSS files (Elementor, Divi, Beaver Builder) and page caches, for one page (id) or the whole site. Use when a page looks unstyled or old after changes.',
  'props' => ['id' => $ID],
  'run' => function ($a) { $id = (int)scmcp_arg($a, 'id', 0); if ($id) scmcp_b_can($id); return ['cleared' => scmcp_b_after_save($id), 'scope' => $id ? "page $id" : 'whole site']; }]);

/* --------------------------------------------------------------- live check */

scmcp_tool(['module' => 'content', 'cap' => 'edit_posts', 'name' => 'page_check', 'title' => 'Check a live page', 'mode' => 'read',
  'desc' => 'Loads a page of this site as visitors see it and reports HTTP status, load time, size, title, meta description, canonical, robots, H1-H3 headings, word count, images without alt text, links, and which builder rendered it. Use it to verify changes.',
  'props' => ['id' => $ID, 'url' => ['type' => 'string', 'description' => 'A URL on this site']],
  'run' => function ($a) {
    $url = !empty($a['id']) ? get_permalink((int)$a['id']) : (string)scmcp_arg($a, 'url', home_url('/'));
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    if (!$url || wp_parse_url($url, PHP_URL_HOST) !== $host) scmcp_fail('Only pages on this site (' . $host . ') can be checked.');
    $t = microtime(true);
    $r = wp_remote_get($url, ['timeout' => 25, 'redirection' => 3, 'user-agent' => 'SiteChat-MCP page check']);
    if (is_wp_error($r)) scmcp_fail('Could not load the page: ' . $r->get_error_message() . ' (some hosts block a site from loading itself).');
    $html = (string)wp_remote_retrieve_body($r);
    $out = ['url' => $url, 'status' => wp_remote_retrieve_response_code($r), 'load_ms' => (int)round((microtime(true) - $t) * 1000), 'size_kb' => round(strlen($html) / 1024, 1), 'cache' => wp_remote_retrieve_header($r, 'x-cache') ?: wp_remote_retrieve_header($r, 'x-litespeed-cache') ?: wp_remote_retrieve_header($r, 'cf-cache-status') ?: null];
    if (!class_exists('DOMDocument') || $html === '') return $out;
    $d = new DOMDocument(); libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="utf-8"?>' . $html); libxml_clear_errors();
    $x = new DOMXPath($d);
    $one = function ($q, $attr = null) use ($x) { $n = $x->query($q)->item(0); return $n ? trim($attr ? $n->getAttribute($attr) : $n->textContent) : null; };
    $out['title'] = $one('//title');
    $out['meta_description'] = $one('//meta[@name="description"]', 'content');
    $out['canonical'] = $one('//link[@rel="canonical"]', 'href');
    $out['robots'] = $one('//meta[@name="robots"]', 'content');
    foreach (['h1', 'h2', 'h3'] as $h) { $l = []; foreach ($x->query('//' . $h) as $n) $l[] = scmcp_b_snip($n->textContent, 100); $out[$h] = array_slice($l, 0, 25); }
    $body = $x->query('//body')->item(0);
    if ($body) { foreach ($x->query('//script|//style|//noscript', $body) as $n) $n->parentNode->removeChild($n); $txt = trim(preg_replace('/\s+/', ' ', $body->textContent)); $out['word_count'] = str_word_count($txt); $out['text_start'] = scmcp_b_snip($txt, 400); }
    $imgs = $x->query('//img'); $noalt = [];
    foreach ($imgs as $i) if (trim($i->getAttribute('alt')) === '') $noalt[] = $i->getAttribute('src') ?: $i->getAttribute('data-src');
    $out['images'] = ['total' => $imgs->length, 'missing_alt' => count($noalt), 'missing_alt_examples' => array_slice($noalt, 0, 10)];
    $in = 0; $ext = 0; foreach ($x->query('//a[@href]') as $l) { $h = wp_parse_url($l->getAttribute('href'), PHP_URL_HOST); if (!$h || $h === $host) $in++; else $ext++; }
    $out['links'] = ['internal' => $in, 'external' => $ext];
    $marks = ['elementor' => 'elementor-element', 'wpbakery' => 'vc_row', 'divi' => 'et_pb_section', 'beaver' => 'fl-builder-content', 'bricks' => 'brxe-', 'oxygen' => 'ct-section', 'avada' => 'fusion-builder-row', 'gutenberg' => 'wp-block-'];
    $out['rendered_by'] = array_keys(array_filter($marks, function ($m) use ($html) { return strpos($html, $m) !== false; }));
    return $out;
  }]);

/* ---------- Additional CSS (Appearance → Customize → Additional CSS) ---------- */
function scmcp_css_denied_reason() {
  $why = [];
  if (defined('DISALLOW_UNFILTERED_HTML') && DISALLOW_UNFILTERED_HTML) $why[] = "wp-config.php sets DISALLOW_UNFILTERED_HTML to true (remove that line or set it to false, if your host allows)";
  if (is_multisite() && !is_super_admin()) $why[] = 'on a multisite network only Super Admins can edit Additional CSS';
  if (!current_user_can('manage_options')) $why[] = 'the AI connection acts as a user who is not an Administrator';
  if (!$why) $why[] = 'a security or role plugin, or your host, removes the "edit_css" permission';
  return 'WordPress does not allow this connection to edit Additional CSS (it needs the "edit_css" permission). Likely reason: ' . implode('; ', $why) . '. '
    . 'Usual causes: DISALLOW_UNFILTERED_HTML set in wp-config.php, a multisite network (Super Admin only), or a connection approved by a user who is not an Administrator. '
    . 'Nothing was changed. Fix one of these, or reconnect the AI while signed in as an Administrator. Alternatives: add the CSS in the page builder\'s own custom CSS box, or in a child theme\'s style.css.';
}
function scmcp_css_validate($css) {
  if (preg_match('#</?\s*(style|script)|<\?php|<\s*[a-z!]#i', $css)) scmcp_fail('That is not plain CSS: HTML tags such as <style> or <script> are not allowed in Additional CSS. Send only CSS rules.');
  $plain = preg_replace(['#/\*.*?\*/#s', '#"(?:\\\\.|[^"\\\\])*"#', "#'(?:\\\\.|[^'\\\\])*'#"], '', $css);
  if (strpos($plain, '/*') !== false) scmcp_fail('The CSS has an unclosed /* comment.');
  if (substr_count($plain, '{') !== substr_count($plain, '}')) scmcp_fail('The CSS has unbalanced braces: ' . substr_count($plain, '{') . ' "{" and ' . substr_count($plain, '}') . ' "}". Nothing was changed.');
}
scmcp_tool(['module' => 'builders', 'cap' => 'edit_theme_options', 'name' => 'custom_css_get', 'title' => 'Read Additional CSS',
  'desc' => 'Returns the site\'s Additional CSS (Appearance → Customize → Additional CSS) for the active theme, and whether this connection is allowed to change it.',
  'props' => [],
  'run' => function ($a) {
    return ['theme' => get_stylesheet(), 'css' => (string)wp_get_custom_css(), 'can_edit' => current_user_can('edit_css'), 'note' => current_user_can('edit_css') ? '' : scmcp_css_denied_reason()];
  }]);
scmcp_tool(['module' => 'builders', 'cap' => 'edit_theme_options', 'name' => 'custom_css_set', 'title' => 'Change Additional CSS', 'mode' => 'write', 'req' => ['css'],
  'desc' => 'Changes the site-wide Additional CSS (Appearance → Customize → Additional CSS) of the active theme. Use this for custom CSS — never edit the custom_css post or options directly. mode "append" (default) adds the CSS at the end; "replace" swaps all of it (needs confirm; the previous CSS is returned so it can be restored). Plain CSS only. WordPress keeps a revision of each change.',
  'props' => ['css' => ['type' => 'string'], 'mode' => ['type' => 'string', 'enum' => ['append', 'replace']], 'confirm' => ['type' => 'boolean']],
  'run' => function ($a) {
    if (!current_user_can('edit_css')) scmcp_fail(scmcp_css_denied_reason(), 'css_permission_denied');
    $css = str_replace("\r\n", "\n", (string)$a['css']);
    scmcp_css_validate($css);
    $mode = ($a['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';
    $prev = (string)wp_get_custom_css();
    if ($mode === 'replace' && $prev !== '') scmcp_require_confirm($a, 'replace all Additional CSS (' . strlen($prev) . ' characters) of theme ' . get_stylesheet());
    $new = $mode === 'replace' ? $css : rtrim($prev) . ($prev !== '' ? "\n\n" : '') . $css;
    scmcp_css_validate($new);
    $r = wp_update_custom_css_post($new);
    if (is_wp_error($r)) scmcp_fail('WordPress refused the CSS: ' . $r->get_error_message());
    if (function_exists('scmcp_purge_all')) scmcp_purge_all();
    return ['ok' => true, 'theme' => get_stylesheet(), 'mode' => $mode, 'css' => (string)wp_get_custom_css(), 'previous_css' => $prev];
  }]);
