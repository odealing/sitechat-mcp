<?php
if (!defined('ABSPATH')) exit;

/**
 * One SEO interface over the popular SEO plugins.
 * Fields: title, description, focus_keyword, canonical, noindex, og_title, og_description, og_image
 */
function scmcp_seo_plugin() {
  if (defined('WPSEO_VERSION')) return 'yoast';
  if (class_exists('RankMath')) return 'rankmath';
  if (function_exists('aioseo') || defined('AIOSEO_VERSION')) return 'aioseo';
  if (defined('SEOPRESS_VERSION')) return 'seopress';
  if (function_exists('the_seo_framework')) return 'tsf';
  return '';
}

function scmcp_seo_keys($plugin) {
  $k = [
    'yoast' => ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'focus_keyword' => '_yoast_wpseo_focuskw', 'canonical' => '_yoast_wpseo_canonical', 'noindex' => '_yoast_wpseo_meta-robots-noindex', 'og_title' => '_yoast_wpseo_opengraph-title', 'og_description' => '_yoast_wpseo_opengraph-description', 'og_image' => '_yoast_wpseo_opengraph-image'],
    'rankmath' => ['title' => 'rank_math_title', 'description' => 'rank_math_description', 'focus_keyword' => 'rank_math_focus_keyword', 'canonical' => 'rank_math_canonical_url', 'noindex' => 'rank_math_robots', 'og_title' => 'rank_math_facebook_title', 'og_description' => 'rank_math_facebook_description', 'og_image' => 'rank_math_facebook_image'],
    'seopress' => ['title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc', 'focus_keyword' => '_seopress_analysis_target_kw', 'canonical' => '_seopress_robots_canonical', 'noindex' => '_seopress_robots_index', 'og_title' => '_seopress_social_fb_title', 'og_description' => '_seopress_social_fb_desc', 'og_image' => '_seopress_social_fb_img'],
    'tsf' => ['title' => '_genesis_title', 'description' => '_genesis_description', 'focus_keyword' => '', 'canonical' => '_genesis_canonical_uri', 'noindex' => '_genesis_noindex', 'og_title' => '_open_graph_title', 'og_description' => '_open_graph_description', 'og_image' => '_social_image_url'],
  ];
  return $k[$plugin] ?? [];
}

function scmcp_aioseo_model($id) {
  if (class_exists('\AIOSEO\Plugin\Common\Models\Post')) return \AIOSEO\Plugin\Common\Models\Post::getPost($id);
  return null;
}

function scmcp_seo_get($id) {
  $plugin = scmcp_seo_plugin();
  if (!$plugin) return ['plugin' => null, 'note' => 'No SEO plugin active. Install one with plugin_install (e.g. wordpress-seo or seo-by-rank-math).'];
  $o = ['plugin' => $plugin];
  if ($plugin === 'aioseo') {
    $m = scmcp_aioseo_model($id);
    $kp = $m && $m->keyphrases ? json_decode(is_string($m->keyphrases) ? $m->keyphrases : wp_json_encode($m->keyphrases), true) : [];
    $o += ['title' => $m->title ?? '', 'description' => $m->description ?? '', 'focus_keyword' => $kp['focus']['keyphrase'] ?? '', 'canonical' => $m->canonical_url ?? '', 'noindex' => !empty($m->robots_noindex), 'og_title' => $m->og_title ?? '', 'og_description' => $m->og_description ?? ''];
  } else {
    foreach (scmcp_seo_keys($plugin) as $f => $key) {
      if (!$key) continue;
      $v = get_post_meta($id, $key, true);
      if ($f === 'noindex') $v = $plugin === 'rankmath' ? in_array('noindex', (array)$v, true) : ($plugin === 'seopress' ? $v === 'yes' : (string)$v === '1');
      $o[$f] = $v;
    }
  }
  // What search engines actually see
  $o['title_length'] = mb_strlen(wp_strip_all_tags((string)($o['title'] ?? '')));
  $o['description_length'] = mb_strlen((string)($o['description'] ?? ''));
  if ($plugin === 'yoast' && class_exists('WPSEO_Replace_Vars') && !empty($o['title'])) $o['title_rendered'] = wpseo_replace_vars($o['title'], get_post($id));
  return $o;
}

function scmcp_seo_set($id, array $f) {
  $plugin = scmcp_seo_plugin();
  if (!$plugin) scmcp_fail('No SEO plugin is active, so SEO fields can\'t be saved. Install Yoast SEO or Rank Math first.');
  if ($plugin === 'aioseo') {
    $m = scmcp_aioseo_model($id);
    if (!$m) scmcp_fail('All in One SEO data model not available');
    if (!$m->post_id) $m->post_id = $id;
    foreach (['title' => 'title', 'description' => 'description', 'canonical' => 'canonical_url', 'og_title' => 'og_title', 'og_description' => 'og_description'] as $in => $col) if (array_key_exists($in, $f)) $m->$col = $f[$in];
    if (array_key_exists('noindex', $f)) { $m->robots_default = !scmcp_bool($f, 'noindex'); $m->robots_noindex = scmcp_bool($f, 'noindex'); }
    if (array_key_exists('focus_keyword', $f)) { $kp = $m->keyphrases ? json_decode(is_string($m->keyphrases) ? $m->keyphrases : wp_json_encode($m->keyphrases), true) : []; $kp['focus'] = ['keyphrase' => $f['focus_keyword'], 'score' => 0, 'analysis' => []]; $m->keyphrases = wp_json_encode($kp); }
    $m->save();
    return scmcp_seo_get($id);
  }
  $keys = scmcp_seo_keys($plugin);
  foreach ($f as $field => $v) {
    if (empty($keys[$field])) continue;
    $key = $keys[$field];
    if ($field === 'noindex') {
      $no = is_bool($v) ? $v : scmcp_bool($f, 'noindex');
      if ($plugin === 'rankmath') { $r = array_values(array_diff((array)get_post_meta($id, $key, true), ['index', 'noindex'])); $r[] = $no ? 'noindex' : 'index'; $v = $r; }
      elseif ($plugin === 'seopress') $v = $no ? 'yes' : '';
      elseif ($plugin === 'yoast') $v = $no ? '1' : '0';
      else $v = $no ? '1' : '';
    }
    if ($field === 'focus_keyword' && is_array($v)) $v = implode(',', $v);
    if ($v === '' || $v === null) delete_post_meta($id, $key); else update_post_meta($id, $key, is_string($v) ? wp_slash($v) : $v);
  }
  // Yoast keeps a separate "indexables" table: rebuild it so the change shows immediately
  if ($plugin === 'yoast' && function_exists('YoastSEO')) {
    try {
      $repo = YoastSEO()->classes->get('Yoast\WP\SEO\Repositories\Indexable_Repository');
      $builder = YoastSEO()->classes->get('Yoast\WP\SEO\Builders\Indexable_Builder');
      $builder->build_for_id_and_type($id, 'post', $repo->find_by_id_and_type($id, 'post', false) ?: false);
    } catch (Throwable $e) { /* indexable refresh is best-effort */ }
  }
  clean_post_cache($id);
  return scmcp_seo_get($id);
}

function scmcp_sitemap_url($plugin) {
  switch ($plugin) {
    case 'yoast': case 'rankmath': return home_url('/sitemap_index.xml');
    case 'aioseo': return home_url('/sitemap.xml');
    case 'seopress': return home_url('/sitemaps.xml');
    default: return home_url('/wp-sitemap.xml');
  }
}

add_action('scmcp_register_tools', function () {

  scmcp_tool(['name' => 'seo_status', 'title' => 'SEO setup overview', 'cap' => 'edit_posts',
    'desc' => 'Which SEO plugin is active, sitemap URL, robots.txt, search-engine visibility, and the option names that hold the SEO plugin\'s global settings (read/change them with option_get / option_update).',
    'run' => function () {
      $p = scmcp_seo_plugin();
      $opts = ['yoast' => ['wpseo', 'wpseo_titles', 'wpseo_social'], 'rankmath' => ['rank-math-options-general', 'rank-math-options-titles', 'rank-math-options-sitemap'], 'aioseo' => ['aioseo_options', 'aioseo_options_dynamic'], 'seopress' => ['seopress_titles_option_name', 'seopress_social_option_name', 'seopress_xml_sitemap_option_name'], 'tsf' => ['autodescription-site-settings']];
      $robots = wp_remote_retrieve_body(wp_remote_get(home_url('/robots.txt'), ['timeout' => 8]));
      return ['seo_plugin' => $p ?: null, 'sitemap' => scmcp_sitemap_url($p), 'robots_txt' => mb_substr($robots, 0, 3000), 'search_engines_discouraged' => !get_option('blog_public'),
              'settings_options' => $opts[$p] ?? [], 'site_title' => get_bloginfo('name'), 'tagline' => get_bloginfo('description')];
    }]);

  scmcp_tool(['name' => 'seo_get', 'title' => 'Get SEO for a post/page', 'cap' => 'edit_posts', 'req' => ['id'],
    'desc' => 'SEO title, meta description, focus keyword, canonical, noindex and social fields of a post/page/product from Yoast, Rank Math, All in One SEO, SEOPress or The SEO Framework.',
    'props' => ['id' => ['type' => 'integer']],
    'run' => function ($a) { scmcp_check_post_cap((int)$a['id']); return scmcp_seo_get((int)$a['id']) + ['post' => scmcp_post_summary((int)$a['id'])]; }]);

  scmcp_tool(['name' => 'seo_update', 'title' => 'Update SEO for posts/pages', 'cap' => 'edit_posts', 'mode' => 'write',
    'desc' => 'Set SEO fields for one post (id + fields) or many (items=[{id, title, description, focus_keyword, canonical, noindex, og_title, og_description}]). Works with the active SEO plugin. Titles ≈50-60 chars, descriptions ≈140-155 chars. Plugin variables like %%sitename%% (Yoast) or %sitename% (Rank Math) are allowed.',
    'props' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'description' => ['type' => 'string'], 'focus_keyword' => ['type' => 'string'], 'canonical' => ['type' => 'string'], 'noindex' => ['type' => 'boolean'],
                'og_title' => ['type' => 'string'], 'og_description' => ['type' => 'string'], 'og_image' => ['type' => 'string'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object']]],
    'run' => function ($a) {
      $items = !empty($a['items']) ? (array)$a['items'] : [$a];
      $out = [];
      foreach ($items as $i) {
        $id = (int)($i['id'] ?? 0); if (!$id) scmcp_fail('Each item needs an id');
        scmcp_check_post_cap($id);
        $fields = array_intersect_key($i, array_flip(['title', 'description', 'focus_keyword', 'canonical', 'noindex', 'og_title', 'og_description', 'og_image']));
        $out[] = ['id' => $id, 'title' => get_the_title($id)] + scmcp_seo_set($id, $fields);
      }
      return count($out) === 1 ? $out[0] : ['updated' => count($out), 'items' => $out];
    }]);

  scmcp_tool(['name' => 'seo_audit', 'title' => 'SEO audit', 'cap' => 'edit_posts',
    'desc' => 'Scan published posts/pages for SEO problems: missing or too long/short SEO titles and descriptions, duplicates, missing focus keyword, noindexed pages, thin content, missing featured image, images without alt text, and missing H2s. Returns a prioritized list to fix with seo_update.',
    'props' => ['types' => ['type' => 'array', 'items' => ['type' => 'string']], 'limit' => ['type' => 'integer', 'description' => 'Max posts to scan (default 300)']],
    'run' => function ($a) {
      $ids = get_posts(['post_type' => scmcp_list(scmcp_arg($a, 'types', ['post', 'page'])), 'post_status' => 'publish', 'posts_per_page' => min(2000, scmcp_int($a, 'limit', 300)), 'fields' => 'ids']);
      $issues = []; $titles = []; $descs = []; $counts = [];
      $add = function ($id, $problem, $sev) use (&$issues, &$counts) { $issues[] = ['id' => $id, 'title' => get_the_title($id), 'problem' => $problem, 'severity' => $sev]; $counts[$problem] = ($counts[$problem] ?? 0) + 1; };
      foreach ($ids as $id) {
        $s = scmcp_seo_get($id); $p = get_post($id); $words = str_word_count(wp_strip_all_tags($p->post_content));
        $t = trim((string)($s['title'] ?? '')); $d = trim((string)($s['description'] ?? ''));
        if ($d === '') $add($id, 'Missing meta description', 'high');
        elseif (mb_strlen($d) > 160) $add($id, 'Meta description too long (>160)', 'medium');
        elseif (mb_strlen($d) < 70) $add($id, 'Meta description too short (<70)', 'low');
        if ($t !== '' && mb_strlen(wp_strip_all_tags($t)) > 65 && strpos($t, '%') === false) $add($id, 'SEO title too long (>65)', 'medium');
        if (isset($s['focus_keyword']) && $s['plugin'] !== 'tsf' && trim((string)$s['focus_keyword']) === '') $add($id, 'No focus keyword', 'low');
        if (!empty($s['noindex'])) $add($id, 'Page is set to noindex (hidden from Google)', 'high');
        if ($words < 300 && $p->post_type === 'post') $add($id, 'Thin content (<300 words)', 'medium');
        if (!has_post_thumbnail($id) && $p->post_type === 'post') $add($id, 'No featured image', 'low');
        if (preg_match_all('/<img\b(?![^>]*\balt=["\'][^"\']+)[^>]*>/i', $p->post_content, $m) && count($m[0])) $add($id, 'Images without alt text in content', 'medium');
        if ($words > 600 && !preg_match('/<h2|wp:heading/i', $p->post_content)) $add($id, 'Long content without H2 subheadings', 'low');
        if ($t !== '') $titles[mb_strtolower($t)][] = $id;
        if ($d !== '') $descs[mb_strtolower($d)][] = $id;
      }
      foreach ($titles as $ids2) if (count($ids2) > 1) foreach ($ids2 as $id) $add($id, 'Duplicate SEO title', 'medium');
      foreach ($descs as $ids2) if (count($ids2) > 1) foreach ($ids2 as $id) $add($id, 'Duplicate meta description', 'medium');
      $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
      usort($issues, function ($x, $y) use ($rank) { return $rank[$x['severity']] <=> $rank[$y['severity']]; });
      return ['seo_plugin' => scmcp_seo_plugin() ?: null, 'scanned' => count($ids), 'summary' => $counts, 'search_engines_discouraged' => !get_option('blog_public'), 'issues' => array_slice($issues, 0, 400)];
    }]);

  scmcp_tool(['name' => 'redirects', 'title' => 'Manage redirects', 'cap' => 'manage_options', 'mode' => 'write', 'req' => ['action'],
    'desc' => 'List, add or delete URL redirects (301/302/307/410). Uses the Redirection plugin or Rank Math if active, otherwise SiteChat\'s built-in redirects. from = old path like /old-page/, to = new URL.',
    'props' => ['action' => ['type' => 'string', 'enum' => ['list', 'add', 'delete']], 'from' => ['type' => 'string'], 'to' => ['type' => 'string'], 'code' => ['type' => 'integer', 'enum' => [301, 302, 307, 410]], 'id' => ['type' => ['integer', 'string']]],
    'run' => function ($a) {
      global $wpdb; $act = $a['action']; $code = scmcp_int($a, 'code', 301);
      $from = isset($a['from']) ? '/' . ltrim(wp_make_link_relative($a['from']), '/') : '';
      // Redirection plugin
      if (class_exists('Red_Item')) {
        $t = $wpdb->prefix . 'redirection_items';
        if ($act === 'list') return ['provider' => 'Redirection', 'items' => $wpdb->get_results("SELECT id, url AS `from`, action_data AS `to`, action_code AS code, status, last_count AS hits FROM $t ORDER BY id DESC LIMIT 300", ARRAY_A)];
        if ($act === 'add') { $r = Red_Item::create(['url' => $from, 'action_data' => ['url' => $a['to'] ?? ''], 'action_type' => $code === 410 ? 'error' : 'url', 'action_code' => $code, 'match_type' => 'url', 'group_id' => (int)$wpdb->get_var("SELECT id FROM {$wpdb->prefix}redirection_groups ORDER BY id LIMIT 1") ?: 1]); scmcp_wp($r); return ['provider' => 'Redirection', 'added' => $from . ' → ' . ($a['to'] ?? '')]; }
        $wpdb->delete($t, ['id' => (int)$a['id']]); return ['provider' => 'Redirection', 'deleted' => (int)$a['id']];
      }
      // Rank Math redirections module
      if (class_exists('RankMath\Redirections\Redirection') && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}rank_math_redirections'")) {
        $t = $wpdb->prefix . 'rank_math_redirections';
        if ($act === 'list') { $rows = $wpdb->get_results("SELECT id, sources, url_to, header_code, status, hits FROM $t ORDER BY id DESC LIMIT 300", ARRAY_A); foreach ($rows as &$r) $r['sources'] = maybe_unserialize($r['sources']); return ['provider' => 'Rank Math', 'items' => $rows]; }
        if ($act === 'add') { $r = \RankMath\Redirections\Redirection::from(['url_to' => $a['to'] ?? '', 'header_code' => $code, 'status' => 'active']); $r->add_source(ltrim($from, '/'), 'exact'); $r->save(); return ['provider' => 'Rank Math', 'added' => $from . ' → ' . ($a['to'] ?? '')]; }
        $wpdb->delete($t, ['id' => (int)$a['id']]); return ['provider' => 'Rank Math', 'deleted' => (int)$a['id']];
      }
      // Built-in
      $rules = (array)get_option('scmcp_redirects', []);
      if ($act === 'list') return ['provider' => 'SiteChat built-in', 'items' => array_map(function ($r, $i) { return ['id' => $i] + $r; }, $rules, array_keys($rules))];
      if ($act === 'add') { if (!$from || empty($a['to'])) scmcp_fail('from and to are required'); $rules[] = ['from' => $from, 'to' => esc_url_raw($a['to']), 'code' => $code]; update_option('scmcp_redirects', array_values($rules)); return ['provider' => 'SiteChat built-in', 'added' => "$from → {$a['to']}"]; }
      unset($rules[(int)$a['id']]); update_option('scmcp_redirects', array_values($rules)); return ['provider' => 'SiteChat built-in', 'deleted' => (int)$a['id']];
    }]);
});
