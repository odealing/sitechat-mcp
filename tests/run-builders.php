<?php
require __DIR__ . '/wp-stubs.php';
define('ELEMENTOR_VERSION', '3.25.0'); define('WPB_VC_VERSION', '7.9'); define('BRICKS_VERSION', '1.11'); define('FL_BUILDER_VERSION', '2.8');
require __DIR__ . '/../wordpress-plugin/sitechat-mcp.php';
update_option('scmcp_settings', scmcp_default_settings()); update_option('scmcp_db_version', SCMCP_VERSION);
do_action('plugins_loaded'); do_action('rest_api_init');
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . (is_string($i) ? $i : json_encode($i)) . "\n"; } }
function run($tool, $args) { $r = scmcp_call_tool($tool, $args); $d = json_decode($r['content'][0]['text'], true); return [$r['isError'], $d ?? $r['content'][0]['text']]; }
function el($id) { return json_decode(get_post_meta($id, '_elementor_data', true), true); }
function findEl($els, $pred) { foreach ($els as $e) { if ($pred($e)) return $e; if (!empty($e['elements']) && ($f = findEl($e['elements'], $pred))) return $f; } return null; }

echo "Shortcode parser\n";
$samples = [
  '[vc_row][vc_column][vc_column_text]<p>Hello [b]world[/b]</p>[/vc_column_text][vc_btn title="Click me" link="url:%2Fcontact"][/vc_column][/vc_row]',
  '[et_pb_section fb_built="1"][et_pb_row][et_pb_column type="4_4"][et_pb_text]<h1>Hi</h1>[/et_pb_text][et_pb_image src="x.jpg" /][/et_pb_column][/et_pb_row][/et_pb_section]',
  'Intro text [gallery ids="1,2"] middle [caption]x[/caption] and a [stray] tag and [/unmatched] end',
];
foreach ($samples as $i => $smp) check("round-trips exactly #$i", scmcp_sc_serialize(scmcp_sc_parse($smp)) === $smp, scmcp_sc_serialize(scmcp_sc_parse($smp)));
$t = scmcp_sc_parse($samples[0]);
check('nesting parsed (row > column > 2 items)', $t[0]['tag'] === 'vc_row' && $t[0]['children'][0]['tag'] === 'vc_column' && count($t[0]['children'][0]['children']) === 2);

echo "Elementor\n";
$elData = [['id' => 'sec1', 'elType' => 'section', 'settings' => [], 'elements' => [['id' => 'col1', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [
  ['id' => 'h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Welcome to Example Co', 'header_size' => 'h1', 'title_color' => '#ffffff'], 'elements' => []],
  ['id' => 't1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => '<p>Call 555-0100 or visit https://example.org/contact/. Path C:\\temp "quoted"</p>'], 'elements' => []],
  ['id' => 'b1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Get a quote', 'link' => ['url' => 'https://example.org/quote/']], 'elements' => []],
]]]]];
$pe = wp_insert_post(['post_title' => 'Elementor home', 'post_type' => 'page', 'post_content' => 'fallback 555-0100']);
update_post_meta($pe, '_elementor_edit_mode', 'builder');
update_post_meta($pe, '_elementor_data', wp_slash(wp_json_encode($elData)));
[$e, $d] = run('builder_status', ['id' => $pe]); check('detects Elementor', !$e && $d['builder'] === 'elementor', $d);
[$e, $d] = run('builder_get', ['id' => $pe]);
$h = array_values(array_filter($d['elements'], function ($r) { return $r['id'] === 'h1'; }))[0] ?? null;
check('outline shows heading text with path', $h && $h['type'] === 'heading' && $h['texts']['title'] === 'Welcome to Example Co', $d);
check('colors are not listed as text', !isset($h['texts']['title_color']));
$b = array_values(array_filter($d['elements'], function ($r) { return $r['id'] === 'b1'; }))[0];
check('button text and link url listed', $b['texts']['text'] === 'Get a quote' && $b['texts']['link.url'] === 'https://example.org/quote/', $b);
[$e, $d] = run('builder_update', ['id' => $pe, 'element' => 'h1', 'set' => ['title' => 'Grow with Example Co', 'settings.title_color' => '#7C3AED']]);
$x = findEl(el($pe), function ($e) { return $e['id'] === 'h1'; });
check('heading updated', !$e && $x['settings']['title'] === 'Grow with Example Co' && $x['settings']['title_color'] === '#7C3AED', $d);
$t1 = findEl(el($pe), function ($e) { return $e['id'] === 't1'; });
check('backslashes, quotes and URLs survive save', strpos($t1['settings']['editor'], 'C:\\temp "quoted"') !== false && strpos($t1['settings']['editor'], 'https://example.org/contact/') !== false, $t1['settings']['editor']);
[$e, $d] = run('builder_update', ['id' => $pe, 'element' => 'b1', 'set' => ['link.url' => 'https://example.org/book/', 'text' => 'Book a call']]);
$x = findEl(el($pe), function ($e) { return $e['id'] === 'b1'; });
check('button link updated (nested path)', $x['settings']['link']['url'] === 'https://example.org/book/' && $x['settings']['text'] === 'Book a call');
[$e, $d] = run('builder_update', ['id' => $pe, 'element' => 'nope', 'set' => ['title' => 'x']]); check('unknown element → clear error', $e && strpos($d['error'], 'not found') !== false, $d);
[$e, $d] = run('builder_add_section', ['id' => $pe, 'widgets' => [['type' => 'heading', 'text' => 'Our services', 'level' => 2], ['type' => 'text', 'html' => '<p>SEO, ads, web.</p>'], ['type' => 'button', 'text' => 'Contact', 'url' => '/contact/'], ['type' => 'spacer', 'height' => 30], ['type' => 'video', 'url' => 'https://youtu.be/dQw4w9WgXcQ']]]);
$data = el($pe);
check('section added at end with 5 widgets', !$e && count($data) === 2 && $data[1]['elType'] === 'section' && count($data[1]['elements'][0]['elements']) === 5, $d);
check('new widgets are real Elementor widgets', array_column($data[1]['elements'][0]['elements'], 'widgetType') === ['heading', 'text-editor', 'button', 'spacer', 'video']);
[$e, $d] = run('builder_add_section', ['id' => $pe, 'position' => 'after', 'element' => 'h1', 'widgets' => [['type' => 'text', 'text' => 'Inserted after heading']]]);
$col = el($pe)[0]['elements'][0]['elements'];
check('insert after an element (inside same column)', $col[1]['elType'] === 'section' && $col[0]['id'] === 'h1', array_column($col, 'elType'));
[$e, $d] = run('builder_element', ['id' => $pe, 'element' => 'h1', 'action' => 'duplicate']);
$col = el($pe)[0]['elements'][0]['elements'];
check('duplicate gives a new id', $col[1]['widgetType'] === 'heading' && $col[1]['id'] !== 'h1' && $col[1]['settings']['title'] === 'Grow with Example Co', $col[1]);
[$e, $d] = run('builder_element', ['id' => $pe, 'element' => 'b1', 'action' => 'move_up']);
$ids = array_column(el($pe)[0]['elements'][0]['elements'], 'id'); check('move_up', array_search('b1', $ids) < array_search('t1', $ids), $ids);
[$e, $d] = run('builder_element', ['id' => $pe, 'element' => 't1', 'action' => 'hide']);
$x = findEl(el($pe), function ($e) { return $e['id'] === 't1'; }); check('hide sets Elementor responsive hide', ($x['settings']['hide_desktop'] ?? '') === 'hidden-desktop' && ($x['settings']['hide_mobile'] ?? '') === 'hidden-mobile');
[$e, $d] = run('builder_element', ['id' => $pe, 'element' => 't1', 'action' => 'remove']); check('remove needs confirm', $e && strpos($d['error'], 'Confirmation required') !== false);
check('…and nothing was removed', findEl(el($pe), function ($e) { return $e['id'] === 't1'; }) !== null);
[$e, $d] = run('builder_element', ['id' => $pe, 'element' => 't1', 'action' => 'remove', 'confirm' => true]); check('remove with confirm', !$e && findEl(el($pe), function ($e) { return $e['id'] === 't1'; }) === null, $d);
[$e, $d] = run('builder_backups', ['id' => $pe]); check('backups kept (max 5)', count($d['backups']) === 5, $d);
[$e, $d] = run('builder_restore', ['id' => $pe, 'backup' => 0, 'confirm' => true]);
check('restore brings the removed element back', !$e && findEl(el($pe), function ($e) { return $e['id'] === 't1'; }) !== null, $d);
[$e, $d] = run('builder_replace_text', ['id' => $pe, 'find' => '555-0100', 'replace' => '555-0199']);
check('replace text: preview by default', $d['dry_run'] === true && $d['total_matches'] >= 1 && strpos(get_post_meta($pe, '_elementor_data', true), '555-0100') !== false, $d);
[$e, $d] = run('builder_replace_text', ['id' => $pe, 'find' => '555-0100', 'replace' => '555-0199', 'dry_run' => false]);
check('replace text applied inside Elementor data', !$e && strpos(get_post_meta($pe, '_elementor_data', true), '555-0199') !== false && strpos(get_post_meta($pe, '_elementor_data', true), '555-0100') === false, $d);
[$e, $d] = run('builder_update', ['id' => $pe, 'element' => 'page', 'set' => ['hide_title' => 'yes']]); check('Elementor page settings', get_post_meta($pe, '_elementor_page_settings', true)['hide_title'] === 'yes', $d);

echo "Elementor templates & global styles\n";
$tpl = wp_insert_post(['post_title' => 'CTA block', 'post_type' => 'elementor_library']);
update_post_meta($tpl, '_elementor_data', wp_slash(wp_json_encode([['id' => 'tsec', 'elType' => 'section', 'settings' => [], 'elements' => [['id' => 'tcol', 'elType' => 'column', 'settings' => [], 'elements' => [['id' => 'th', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Ready to grow?'], 'elements' => []]]]]]])));
update_post_meta($tpl, '_elementor_template_type', 'section');
[$e, $d] = run('builder_templates', []); check('templates listed', in_array($tpl, array_column($d['templates'], 'template')), $d);
[$e, $d] = run('builder_template_apply', ['template' => $tpl, 'id' => $pe]);
$data = el($pe); $last = end($data);
check('template appended with fresh ids', !$e && $last['id'] !== 'tsec' && $last['elements'][0]['elements'][0]['settings']['title'] === 'Ready to grow?', $d);
[$e, $d] = run('builder_template_apply', ['template' => $tpl, 'id' => $pe, 'mode' => 'replace']); check('replace mode needs confirm', $e);
[$e, $d] = run('builder_template_save', ['id' => $pe, 'title' => 'Home layout']); check('page saved as template', !$e && get_post($d['saved'])->post_type === 'elementor_library' && get_post_meta($d['saved'], '_elementor_data', true), $d);
$kit = wp_insert_post(['post_title' => 'Kit', 'post_type' => 'elementor_library']); update_option('elementor_active_kit', $kit);
update_post_meta($kit, '_elementor_page_settings', ['system_colors' => [['_id' => 'primary', 'title' => 'Primary', 'color' => '#6EC1E4'], ['_id' => 'secondary', 'title' => 'Secondary', 'color' => '#54595F']], 'container_width' => ['size' => 1140]]);
[$e, $d] = run('builder_styles_get', ['builder' => 'elementor']); check('global colors read', $d['system_colors'][0]['color'] === '#6EC1E4', $d);
[$e, $d] = run('builder_styles_update', ['builder' => 'elementor', 'set' => ['system_colors.0.color' => '#7C3AED']]); check('global style change needs confirm', $e);
[$e, $d] = run('builder_styles_update', ['builder' => 'elementor', 'set' => ['system_colors.0.color' => '#7C3AED'], 'confirm' => true]);
check('global color changed, old value returned for undo', !$e && get_post_meta($kit, '_elementor_page_settings', true)['system_colors'][0]['color'] === '#7C3AED' && $d['previous_values']['system_colors.0.color'] === '#6EC1E4', $d);

echo "WPBakery / Visual Composer\n";
$pw = wp_insert_post(['post_title' => 'VC page', 'post_content' => $samples[0]]);
[$e, $d] = run('builder_get', ['id' => $pw]); check('detects WPBakery', $d['builder'] === 'wpbakery', $d);
$types = array_column($d['elements'], 'type', 'id');
check('outline ids are paths', ($types['s:0.0.0'] ?? '') === 'vc_column_text' && ($types['s:0.0.1'] ?? '') === 'vc_btn', $types);
[$e, $d] = run('builder_update', ['id' => $pw, 'element' => 's:0.0.1', 'set' => ['attrs.title' => 'Book "now"']]);
check('shortcode attribute updated & escaped', strpos(get_post_field('post_content', $pw), 'title="Book &quot;now&quot;"') !== false, get_post_field('post_content', $pw));
[$e, $d] = run('builder_update', ['id' => $pw, 'element' => 's:0.0.0', 'set' => ['content' => '<p>New intro</p>']]);
check('shortcode inner content updated', strpos(get_post_field('post_content', $pw), '[vc_column_text]<p>New intro</p>[/vc_column_text]') !== false, get_post_field('post_content', $pw));
[$e, $d] = run('builder_element', ['id' => $pw, 'element' => 's:0', 'action' => 'hide']); check('hide row', strpos(get_post_field('post_content', $pw), '[vc_row disable_element="yes"]') !== false, get_post_field('post_content', $pw));
[$e, $d] = run('builder_add_section', ['id' => $pw, 'widgets' => [['type' => 'heading', 'text' => 'FAQ'], ['type' => 'html', 'html' => '<b>x</b>']]]);
check('VC row added', substr_count(get_post_field('post_content', $pw), '[vc_row') === 2 && strpos(get_post_field('post_content', $pw), 'vc_custom_heading text="FAQ"') !== false, get_post_field('post_content', $pw));

echo "Divi\n";
$pd = wp_insert_post(['post_title' => 'Divi page', 'post_content' => $samples[1]]);
[$e, $d] = run('builder_get', ['id' => $pd]); check('detects Divi', $d['builder'] === 'divi');
$txt = array_values(array_filter($d['elements'], function ($r) { return $r['type'] === 'et_pb_text'; }))[0];
[$e, $d] = run('builder_update', ['id' => $pd, 'element' => $txt['id'], 'set' => ['content' => '<h1>Hello St. Louis</h1>']]);
check('Divi text module updated', strpos(get_post_field('post_content', $pd), '[et_pb_text]<h1>Hello St. Louis</h1>[/et_pb_text]') !== false && get_post_meta($pd, '_et_pb_use_builder', true) === 'on');
[$e, $d] = run('builder_element', ['id' => $pd, 'element' => 's:0', 'action' => 'hide']); check('Divi hide', strpos(get_post_field('post_content', $pd), 'disabled_on="on|on|on"') !== false);
check('self-closing tag kept', strpos(get_post_field('post_content', $pd), '[et_pb_image src="x.jpg" /]') !== false, get_post_field('post_content', $pd));

echo "Block editor\n";
$pg = wp_insert_post(['post_title' => 'Blocks', 'post_content' => "<!-- wp:heading --><h2 class=\"wp-block-heading\">Old title</h2><!-- /wp:heading -->\n\n<!-- wp:group --><div class=\"wp-block-group\"><!-- wp:paragraph --><p>Inside</p><!-- /wp:paragraph --></div><!-- /wp:group -->"]);
[$e, $d] = run('builder_get', ['id' => $pg]); $ids = array_column($d['elements'], 'type', 'id');
check('blocks outline incl. nested', ($ids['b:0'] ?? '') === 'core/heading' && ($ids['b:2.0'] ?? '') === 'core/paragraph', $ids);
[$e, $d] = run('builder_update', ['id' => $pg, 'element' => 'b:2.0', 'set' => ['html' => '<p>Changed inside</p>']]);
check('nested block html updated', strpos(get_post_field('post_content', $pg), '<!-- wp:paragraph --><p>Changed inside</p><!-- /wp:paragraph -->') !== false, get_post_field('post_content', $pg));
[$e, $d] = run('builder_update', ['id' => $pg, 'element' => 'b:2', 'set' => ['html' => 'x']]); check('container block html refused', $e);
[$e, $d] = run('builder_add_section', ['id' => $pg, 'position' => 'start', 'widgets' => [['type' => 'heading', 'text' => 'Top', 'level' => 1], ['type' => 'button', 'text' => 'Go', 'url' => 'https://example.com/go']]]);
check('blocks inserted at start', strpos(get_post_field('post_content', $pg), '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Top</h1>') === 0 && strpos(get_post_field('post_content', $pg), 'wp-block-button__link') !== false, get_post_field('post_content', $pg));
$pn = wp_insert_post(['post_title' => 'Empty', 'post_content' => '']);
[$e, $d] = run('builder_add_section', ['id' => $pn, 'builder' => 'elementor', 'widgets' => [['type' => 'heading', 'text' => 'Fresh']]]);
check('empty page started in Elementor', !$e && get_post_meta($pn, '_elementor_edit_mode', true) === 'builder' && el($pn)[0]['elType'] === 'section', $d);
[$e, $d] = run('builder_add_section', ['id' => $pg, 'builder' => 'elementor', 'widgets' => [['type' => 'heading', 'text' => 'x']]]); check('converting a non-empty page is refused without convert', $e && strpos($d['error'], 'convert=true') !== false, $d);

echo "Bricks\n";
$pb = wp_insert_post(['post_title' => 'Bricks page']);
update_post_meta($pb, '_bricks_page_content_2', [['id' => 'sec001', 'name' => 'section', 'parent' => 0, 'children' => ['con001'], 'settings' => []], ['id' => 'con001', 'name' => 'container', 'parent' => 'sec001', 'children' => ['hed001', 'txt001'], 'settings' => []], ['id' => 'hed001', 'name' => 'heading', 'parent' => 'con001', 'children' => [], 'settings' => ['text' => 'Bricks title', 'tag' => 'h1']], ['id' => 'txt001', 'name' => 'text-basic', 'parent' => 'con001', 'children' => [], 'settings' => ['text' => 'Some text here']]]);
update_post_meta($pb, '_bricks_editor_mode', 'bricks');
[$e, $d] = run('builder_get', ['id' => $pb]); check('Bricks outline with depth', $d['builder'] === 'bricks' && $d['elements'][2]['id'] === 'hed001' && $d['elements'][2]['depth'] === 2 && $d['elements'][2]['texts']['text'] === 'Bricks title', $d);
run('builder_update', ['id' => $pb, 'element' => 'hed001', 'set' => ['text' => 'New Bricks title']]);
$bd = get_post_meta($pb, '_bricks_page_content_2', true); check('Bricks heading updated', $bd[2]['settings']['text'] === 'New Bricks title');
run('builder_element', ['id' => $pb, 'element' => 'hed001', 'action' => 'duplicate']);
$bd = get_post_meta($pb, '_bricks_page_content_2', true); $con = array_values(array_filter($bd, function ($e) { return $e['id'] === 'con001'; }))[0];
check('Bricks duplicate linked into parent', count($con['children']) === 3 && $con['children'][0] === 'hed001' && $con['children'][1] !== 'hed001', $con);
[$e, $d] = run('builder_add_section', ['id' => $pb, 'widgets' => [['type' => 'heading', 'text' => 'Bricks new'], ['type' => 'button', 'text' => 'Go', 'url' => '/go']]]);
$bd = get_post_meta($pb, '_bricks_page_content_2', true); check('Bricks section added', !$e && count(array_filter($bd, function ($e) { return $e['name'] === 'section'; })) === 2, $d);
run('builder_element', ['id' => $pb, 'element' => 'con001', 'action' => 'remove', 'confirm' => true]);
$bd = get_post_meta($pb, '_bricks_page_content_2', true); check('Bricks remove cascades to children', !array_filter($bd, function ($e) { return in_array($e['id'], ['con001', 'hed001', 'txt001'], true); }) && !in_array('con001', $bd[0]['children']), array_column($bd, 'id'));

echo "Beaver Builder\n";
$pf = wp_insert_post(['post_title' => 'BB page']);
$n = function ($id, $type, $parent, $pos, $settings) { return (object)['node' => $id, 'type' => $type, 'parent' => $parent, 'position' => $pos, 'settings' => (object)$settings]; };
update_post_meta($pf, '_fl_builder_data', ['r1' => $n('r1', 'row', null, 0, []), 'g1' => $n('g1', 'column-group', 'r1', 0, []), 'c1' => $n('c1', 'column', 'g1', 0, ['size' => 100]), 'm1' => $n('m1', 'module', 'c1', 0, ['type' => 'heading', 'heading' => 'BB Title', 'tag' => 'h2']), 'm2' => $n('m2', 'module', 'c1', 1, ['type' => 'rich-text', 'text' => '<p>BB text</p>'])]);
update_post_meta($pf, '_fl_builder_enabled', 1);
[$e, $d] = run('builder_get', ['id' => $pf]); $m1 = array_values(array_filter($d['elements'], function ($r) { return $r['id'] === 'm1'; }))[0] ?? null;
check('Beaver outline (module type + text)', $d['builder'] === 'beaver' && $m1 && $m1['type'] === 'heading' && $m1['texts']['heading'] === 'BB Title', $d);
run('builder_update', ['id' => $pf, 'element' => 'm1', 'set' => ['heading' => 'New BB Title']]);
$fd = get_post_meta($pf, '_fl_builder_data', true); check('Beaver heading updated (object kept)', is_object($fd['m1']->settings) && $fd['m1']->settings->heading === 'New BB Title' && get_post_meta($pf, '_fl_builder_draft', true)['m1']->settings->heading === 'New BB Title');
run('builder_element', ['id' => $pf, 'element' => 'm2', 'action' => 'move_up']); $fd = get_post_meta($pf, '_fl_builder_data', true); check('Beaver move_up swaps positions', $fd['m2']->position === 0 && $fd['m1']->position === 1);
run('builder_element', ['id' => $pf, 'element' => 'm1', 'action' => 'hide']); $fd = get_post_meta($pf, '_fl_builder_data', true); check('Beaver hide', $fd['m1']->settings->visibility_display === '0');
run('builder_element', ['id' => $pf, 'element' => 'r1', 'action' => 'remove', 'confirm' => true]); check('Beaver remove cascades', get_post_meta($pf, '_fl_builder_data', true) === []);
[$e, $d] = run('builder_add_section', ['id' => $pf, 'widgets' => [['type' => 'heading', 'text' => 'x']]]); check('Beaver new sections: clear message', $e && strpos($d['error'], 'cannot be created automatically') !== false, $d);

echo "Oxygen\n";
$po = wp_insert_post(['post_title' => 'Oxy']);
update_post_meta($po, 'ct_builder_json', wp_slash(json_encode(['id' => 0, 'name' => 'root', 'children' => [['id' => 1, 'name' => 'ct_section', 'options' => [], 'children' => [['id' => 2, 'name' => 'ct_headline', 'options' => ['ct_content' => 'Oxy title 555-0100']]]]]])));
update_post_meta($po, 'ct_builder_shortcodes', '[ct_section ct_options=\'{"ct_id":1}\'][ct_headline ct_options=\'{"ct_id":2}\']Oxy title 555-0100[/ct_headline][/ct_section]');
[$e, $d] = run('builder_get', ['id' => $po]); check('Oxygen outline', $d['builder'] === 'oxygen' && ($d['elements'][1]['texts']['ct_content'] ?? '') === 'Oxy title 555-0100', $d);
[$e, $d] = run('builder_update', ['id' => $po, 'element' => '2', 'set' => ['ct_content' => 'x']]); check('Oxygen structural edit explains limit', $e && strpos($d['error'], 'builder_replace_text') !== false);
[$e, $d] = run('builder_replace_text', ['ids' => [$po, $pw], 'find' => '555-0100', 'replace' => '555-0199', 'dry_run' => false]); check('multi-page replace needs confirm', $e);
[$e, $d] = run('builder_replace_text', ['ids' => [$po], 'find' => '555-0100', 'replace' => '555-0199', 'dry_run' => false]);
check('Oxygen json + shortcodes both replaced', !$e && strpos(get_post_meta($po, 'ct_builder_json', true), '555-0199') !== false && strpos(get_post_meta($po, 'ct_builder_shortcodes', true), '555-0199') !== false, $d);

echo "Site-wide\n";
function sync_db() { global $wpdb; $wpdb->query("DROP TABLE IF EXISTS wp_posts; DROP TABLE IF EXISTS wp_postmeta; CREATE TABLE wp_posts (ID INTEGER, post_type TEXT, post_status TEXT, post_content TEXT); CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);");
  foreach ($GLOBALS['__posts'] as $p) $wpdb->insert('wp_posts', ['ID' => $p->ID, 'post_type' => $p->post_type, 'post_status' => $p->post_status, 'post_content' => $p->post_content]);
  foreach ($GLOBALS['__meta'] as $id => $m) foreach ($m as $k => $v) $wpdb->insert('wp_postmeta', ['post_id' => $id, 'meta_key' => $k, 'meta_value' => is_scalar($v) ? (string)$v : serialize($v)]); }
$pz = wp_insert_post(['post_title' => 'Old phone page', 'post_content' => '[vc_row][vc_column][vc_column_text]Call 555-0123[/vc_column_text][/vc_column][/vc_row]']);
$pz2 = wp_insert_post(['post_title' => 'El phone', 'post_content' => '']); update_post_meta($pz2, '_elementor_edit_mode', 'builder'); update_post_meta($pz2, '_elementor_data', wp_slash(wp_json_encode([['id' => 'a1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Ring 555-0123'], 'elements' => []]])));
sync_db();
[$e, $d] = run('builder_status', []); $u = array_column($d['builders'], 'pages_using', 'builder'); check('site-wide usage counts', !$e && $u['elementor'] >= 3 && $u['wpbakery'] >= 2 && isset($u['gutenberg']), $d);
[$e, $d] = run('builder_replace_text', ['all' => true, 'find' => '555-0123', 'replace' => '555-0199']); check('all=true preview finds both builders', !$e && $d['pages'] === 2 && $d['dry_run'], $d);
[$e, $d] = run('builder_replace_text', ['all' => true, 'find' => '555-0123', 'replace' => '555-0199', 'dry_run' => false, 'confirm' => true]);
check('all=true applied to WPBakery + Elementor', !$e && strpos(get_post_field('post_content', $pz), '555-0199') !== false && strpos(get_post_meta($pz2, '_elementor_data', true), '555-0199') !== false, $d);

echo "\nRESULT: $pass passed, $fail failed\n";
