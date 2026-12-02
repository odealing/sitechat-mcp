<?php
if (!defined('ABSPATH')) exit;

$scmcp_post_fields = [
  'title' => ['type' => 'string', 'description' => 'Title'],
  'content' => ['type' => 'string', 'description' => 'Body. HTML or Gutenberg block markup (<!-- wp:paragraph -->…). Plain text paragraphs are fine too.'],
  'excerpt' => ['type' => 'string'],
  'status' => ['type' => 'string', 'enum' => ['draft', 'publish', 'pending', 'private', 'future'], 'description' => 'Default draft. Use future + date to schedule.'],
  'slug' => ['type' => 'string'],
  'date' => ['type' => 'string', 'description' => 'Publish date, site time, e.g. 2026-12-24 09:00:00'],
  'author' => ['type' => 'integer', 'description' => 'User ID'],
  'parent' => ['type' => 'integer', 'description' => 'Parent page ID'],
  'categories' => ['type' => 'array', 'items' => ['type' => ['string', 'integer']], 'description' => 'Category names or IDs (missing names are created)'],
  'tags' => ['type' => 'array', 'items' => ['type' => ['string', 'integer']], 'description' => 'Tag names or IDs'],
  'featured_image' => ['type' => ['integer', 'string'], 'description' => 'Featured image: a media ID, or a direct image URL (downloaded into the media library)'],
  'import_images' => ['type' => 'boolean', 'description' => 'Default true: images in content that are not in the media library yet are downloaded into it, attached to this post, and the <img> tags are pointed at the local copies'],
  'featured_from_content' => ['type' => 'boolean', 'description' => 'Default true: if the post has no featured image, use the first image in the content'],
  'template' => ['type' => 'string', 'description' => 'Page template file name'],
  'menu_order' => ['type' => 'integer'],
  'comment_status' => ['type' => 'string', 'enum' => ['open', 'closed']],
  'password' => ['type' => 'string', 'description' => 'Password-protect the post'],
  'sticky' => ['type' => 'boolean'],
  'meta' => ['type' => 'object', 'description' => 'Custom fields to set: {"key":"value"}'],
  'seo' => ['type' => 'object', 'description' => 'Optional SEO fields for the active SEO plugin: {title, description, focus_keyword, canonical, noindex}'],
];

function scmcp_apply_post_fields($id, array $a, $creating) {
  $data = [];
  $map = ['title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'status' => 'post_status', 'slug' => 'post_name',
          'author' => 'post_author', 'parent' => 'post_parent', 'menu_order' => 'menu_order', 'comment_status' => 'comment_status', 'password' => 'post_password'];
  foreach ($map as $k => $f) if (array_key_exists($k, $a)) $data[$f] = $a[$k];
  if (!empty($a['date'])) { $data['post_date'] = $a['date']; $data['post_date_gmt'] = get_gmt_from_date($a['date']); $data['edit_date'] = true; }
  if (isset($data['post_content']) && !preg_match('/<[a-z!]/i', $data['post_content'])) $data['post_content'] = wpautop($data['post_content']);
  if ($creating) {
    $data['post_type'] = $a['type'] ?? 'post';
    $data += ['post_status' => 'draft', 'post_title' => ''];
    if (!post_type_exists($data['post_type'])) scmcp_fail('Unknown post type: ' . $data['post_type']);
    $pto = get_post_type_object($data['post_type']);
    if (!current_user_can($pto->cap->create_posts)) scmcp_fail('Not allowed to create ' . $pto->label);
    $id = scmcp_wp(wp_insert_post(wp_slash($data), true));
  } elseif ($data) {
    $data['ID'] = $id;
    scmcp_wp(wp_update_post(wp_slash($data), true));
  }
  $type = get_post_type($id);
  if (array_key_exists('categories', $a) && is_object_in_taxonomy($type, 'category')) wp_set_post_categories($id, scmcp_resolve_terms('category', $a['categories']));
  if (array_key_exists('tags', $a) && is_object_in_taxonomy($type, 'post_tag')) wp_set_post_terms($id, scmcp_resolve_terms('post_tag', $a['tags']), 'post_tag');
  if (!empty($a['featured_image'])) {
    $mid = is_numeric($a['featured_image']) ? (int)$a['featured_image'] : scmcp_sideload($a['featured_image'], $id, $a['title'] ?? get_the_title($id), $a['title'] ?? get_the_title($id));
    scmcp_set_featured($id, $mid);
  }
  $GLOBALS['scmcp_image_report'] = null;
  if (array_key_exists('content', $a) && scmcp_bool($a, 'import_images', true)) {
    $GLOBALS['scmcp_image_report'] = scmcp_import_post_images($id, scmcp_bool($a, 'featured_from_content', true));
  }
  if (!empty($a['template'])) update_post_meta($id, '_wp_page_template', sanitize_text_field($a['template']));
  if (array_key_exists('sticky', $a)) scmcp_bool($a, 'sticky') ? stick_post($id) : unstick_post($id);
  if (!empty($a['meta']) && is_array($a['meta'])) foreach ($a['meta'] as $k => $v) update_post_meta($id, sanitize_key($k), wp_slash($v));
  if (!empty($a['seo']) && is_array($a['seo']) && function_exists('scmcp_seo_set')) scmcp_seo_set($id, $a['seo']);
  return $id;
}

/** Image results for the tool response (only when something happened). */
function scmcp_image_report($id) {
  $r = $GLOBALS['scmcp_image_report'] ?? null;
  $out = [];
  if ($r && $r['imported']) $out['images_imported'] = $r['imported'];
  if ($r && $r['failed']) $out['images_failed'] = $r['failed'];
  $t = get_post_thumbnail_id($id);
  $out['featured_image'] = $t ? ['id' => (int)$t, 'url' => wp_get_attachment_url($t)] : null;
  return $out;
}

function scmcp_check_post_cap($id, $cap = 'edit_post') {
  $p = get_post($id);
  if (!$p) scmcp_fail("Post $id not found");
  if (!current_user_can($cap, $p->ID)) scmcp_fail("Not allowed to modify post $id");
  return $p;
}

add_action('scmcp_register_tools', function () {
  global $scmcp_post_fields;

  scmcp_tool(['name' => 'posts_list', 'title' => 'List / search posts & pages', 'cap' => 'edit_posts',
    'desc' => 'List or search posts, pages or any custom post type. Returns id, title, status, link, dates, author and a short excerpt.',
    'props' => [
      'type' => ['type' => 'string', 'description' => 'post (default), page, product, any custom type, or "any"'],
      'status' => ['type' => 'string', 'description' => 'publish, draft, pending, private, future, trash, or any (default any except trash)'],
      'search' => ['type' => 'string'], 'author' => ['type' => 'integer'],
      'category' => ['type' => 'string', 'description' => 'Category slug or ID'], 'tag' => ['type' => 'string'],
      'after' => ['type' => 'string', 'description' => 'Only posts after this date (YYYY-MM-DD)'], 'before' => ['type' => 'string'],
      'orderby' => ['type' => 'string', 'enum' => ['date', 'modified', 'title', 'menu_order', 'ID', 'comment_count', 'rand']], 'order' => ['type' => 'string', 'enum' => ['DESC', 'ASC']],
      'per_page' => ['type' => 'integer', 'description' => '1-100, default 20'], 'page' => ['type' => 'integer'],
    ],
    'run' => function ($a) {
      $q = ['post_type' => scmcp_arg($a, 'type', 'post'), 'post_status' => scmcp_arg($a, 'status', 'any'), 'posts_per_page' => scmcp_per_page($a), 'paged' => max(1, scmcp_int($a, 'page', 1)),
            'orderby' => scmcp_arg($a, 'orderby', 'date'), 'order' => scmcp_arg($a, 'order', 'DESC'), 's' => scmcp_arg($a, 'search', ''), 'ignore_sticky_posts' => true];
      if (!empty($a['author'])) $q['author'] = (int)$a['author'];
      if (!empty($a['category'])) is_numeric($a['category']) ? $q['cat'] = (int)$a['category'] : $q['category_name'] = $a['category'];
      if (!empty($a['tag'])) $q['tag'] = $a['tag'];
      if (!empty($a['after']) || !empty($a['before'])) $q['date_query'] = [array_filter(['after' => $a['after'] ?? null, 'before' => $a['before'] ?? null, 'inclusive' => true])];
      $wq = new WP_Query($q);
      return ['total' => (int)$wq->found_posts, 'pages' => (int)$wq->max_num_pages, 'page' => $q['paged'], 'items' => array_map('scmcp_post_summary', $wq->posts)];
    }]);

  scmcp_tool(['name' => 'post_get', 'title' => 'Get a post/page', 'cap' => 'edit_posts', 'req' => ['id'],
    'desc' => 'Get one post/page/CPT by ID (or slug+type) with full content, categories, tags, featured image, custom fields, and SEO data.',
    'props' => ['id' => ['type' => ['integer', 'string'], 'description' => 'Post ID or slug'], 'type' => ['type' => 'string', 'description' => 'Post type when looking up by slug'],
                'include_meta' => ['type' => 'boolean', 'description' => 'Include all custom fields (default true)']],
    'run' => function ($a) {
      $id = $a['id'];
      if (!is_numeric($id)) { $p = get_page_by_path($id, OBJECT, scmcp_arg($a, 'type', ['post', 'page'])); $id = $p ? $p->ID : 0; }
      $p = scmcp_check_post_cap((int)$id);
      $out = scmcp_post_summary($p);
      $out['content'] = $p->post_content;
      $out['excerpt_raw'] = $p->post_excerpt;
      $out['menu_order'] = $p->menu_order; $out['comment_status'] = $p->comment_status; $out['template'] = get_page_template_slug($p);
      $out['featured_image'] = has_post_thumbnail($p) ? scmcp_media_summary(get_post_thumbnail_id($p)) : null;
      $out['terms'] = [];
      foreach (get_object_taxonomies($p->post_type) as $tax) { $t = wp_get_post_terms($p->ID, $tax, ['fields' => 'names']); if ($t && !is_wp_error($t)) $out['terms'][$tax] = $t; }
      if (scmcp_bool($a, 'include_meta', true)) {
        $meta = [];
        foreach (get_post_meta($p->ID) as $k => $v) { if ($k[0] === '_' && !preg_match('/^_(yoast|aioseo|seopress|genesis|wp_page_template|thumbnail_id|elementor_edit_mode)/', $k)) continue; $meta[$k] = scmcp_redact($k, maybe_unserialize($v[0])); }
        $out['meta'] = $meta;
      }
      if (function_exists('scmcp_seo_get')) $out['seo'] = scmcp_seo_get($p->ID);
      return $out;
    }]);

  scmcp_tool(['name' => 'post_create', 'title' => 'Create a post/page', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['title'],
    'desc' => 'Create a post, page or custom post type. Saves as draft unless status is set. Can set categories, tags, featured image (ID or URL), custom fields and SEO title/description.',
    'props' => ['type' => ['type' => 'string', 'description' => 'post (default), page, or a custom post type']] + $scmcp_post_fields,
    'run' => function ($a) {
      if (($a['status'] ?? '') === 'publish' && !current_user_can('publish_posts')) scmcp_fail('Not allowed to publish');
      $id = scmcp_apply_post_fields(0, $a, true);
      return ['created' => scmcp_post_summary($id), 'edit_link' => get_edit_post_link($id, 'raw'), 'preview_link' => get_preview_post_link($id)] + scmcp_image_report($id);
    }]);

  scmcp_tool(['name' => 'post_update', 'title' => 'Update a post/page', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Update any field of an existing post/page/CPT: title, content, status (publish/unpublish), slug, date, categories, tags, featured image, custom fields, SEO.',
    'props' => ['id' => ['type' => 'integer']] + $scmcp_post_fields,
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id']);
      scmcp_apply_post_fields($p->ID, $a, false);
      return ['updated' => scmcp_post_summary($p->ID)] + scmcp_image_report($p->ID);
    }]);

  scmcp_tool(['name' => 'post_import_images', 'title' => 'Import a post\'s images into the media library', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Fixes a post or page whose images still point at other websites: downloads every image in its content into the media library, attaches them to the post, rewrites the image tags to the local copies, and (unless featured=false) sets the first image as featured image when it has none. Use on posts created before, or pasted from elsewhere. For page builder layouts use builder tools.',
    'props' => ['id' => ['type' => 'integer'], 'featured' => ['type' => 'boolean', 'description' => 'Default true']],
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id']);
      $r = scmcp_import_post_images($p->ID, scmcp_bool($a, 'featured', true));
      $t = get_post_thumbnail_id($p->ID);
      return ['id' => $p->ID, 'title' => get_the_title($p), 'imported' => $r['imported'], 'failed' => $r['failed'], 'featured_image' => $t ? ['id' => (int)$t, 'url' => wp_get_attachment_url($t)] : null,
        'note' => $r['imported'] || $r['failed'] ? '' : 'No outside images found in the content.'];
    }]);

  scmcp_tool(['name' => 'post_delete', 'title' => 'Trash or delete a post/page', 'cap' => 'delete_posts', 'mode' => 'danger', 'gate' => 'allow_delete', 'req' => ['id'],
    'desc' => 'Move a post/page to the trash (default, can be restored) or permanently delete it with force=true.',
    'props' => ['id' => ['type' => 'integer'], 'force' => ['type' => 'boolean', 'description' => 'Permanently delete instead of trashing']],
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id'], 'delete_post');
      $title = get_the_title($p);
      $r = scmcp_bool($a, 'force') ? wp_delete_post($p->ID, true) : wp_trash_post($p->ID);
      if (!$r) scmcp_fail('Could not delete');
      return ['done' => true, 'id' => $p->ID, 'title' => $title, 'action' => scmcp_bool($a, 'force') ? 'permanently deleted' : 'moved to trash'];
    }]);

  scmcp_tool(['name' => 'post_restore', 'title' => 'Restore from trash', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Restore a trashed post/page.', 'props' => ['id' => ['type' => 'integer']],
    'run' => function ($a) { $p = scmcp_check_post_cap((int)$a['id']); if (!wp_untrash_post($p->ID)) scmcp_fail('Not in trash or could not restore'); return ['restored' => scmcp_post_summary($p->ID)]; }]);

  scmcp_tool(['name' => 'post_duplicate', 'title' => 'Duplicate a post/page', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Copy a post/page (content, terms, featured image, custom fields incl. page-builder data) into a new draft.',
    'props' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string', 'description' => 'Title for the copy (default: original + " (copy)")']],
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id']);
      $new = scmcp_wp(wp_insert_post(wp_slash(['post_type' => $p->post_type, 'post_title' => scmcp_arg($a, 'title', $p->post_title . ' (copy)'), 'post_content' => $p->post_content, 'post_excerpt' => $p->post_excerpt, 'post_status' => 'draft', 'post_parent' => $p->post_parent, 'menu_order' => $p->menu_order, 'post_author' => get_current_user_id()]), true));
      foreach (get_object_taxonomies($p->post_type) as $tax) wp_set_object_terms($new, wp_get_object_terms($p->ID, $tax, ['fields' => 'ids']), $tax);
      foreach (get_post_meta($p->ID) as $k => $vals) { if (in_array($k, ['_edit_lock', '_edit_last', '_wp_old_slug'], true)) continue; foreach ($vals as $v) add_post_meta($new, $k, wp_slash(maybe_unserialize($v))); }
      return ['copy' => scmcp_post_summary($new), 'edit_link' => get_edit_post_link($new, 'raw')];
    }]);

  scmcp_tool(['name' => 'post_types', 'title' => 'List post types', 'cap' => 'edit_posts',
    'desc' => 'List all public post types (posts, pages, products, portfolios, etc.) with their taxonomies and counts.',
    'run' => function () {
      $out = [];
      foreach (get_post_types(['show_ui' => true], 'objects') as $t) {
        if (in_array($t->name, ['wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face'], true)) continue;
        $c = wp_count_posts($t->name);
        $out[] = ['name' => $t->name, 'label' => $t->label, 'public' => $t->public, 'hierarchical' => $t->hierarchical, 'taxonomies' => get_object_taxonomies($t->name), 'published' => (int)($c->publish ?? 0), 'drafts' => (int)($c->draft ?? 0), 'rest_base' => $t->rest_base ?: $t->name];
      }
      return $out;
    }]);

  scmcp_tool(['name' => 'post_meta', 'title' => 'Get/set/delete custom fields', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Read all custom fields of a post (no key), read one, set one (value), or delete one (delete=true). Works for ACF fields and page-builder data too.',
    'props' => ['id' => ['type' => 'integer'], 'key' => ['type' => 'string'], 'value' => ['description' => 'Value to set (any JSON type)'], 'delete' => ['type' => 'boolean']],
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id']);
      $key = scmcp_arg($a, 'key');
      if (!$key) { $m = []; foreach (get_post_meta($p->ID) as $k => $v) $m[$k] = scmcp_redact($k, count($v) > 1 ? array_map('maybe_unserialize', $v) : maybe_unserialize($v[0])); return $m; }
      if (scmcp_bool($a, 'delete')) { delete_post_meta($p->ID, $key); return ['deleted' => $key]; }
      if (array_key_exists('value', $a)) {
        if (function_exists('update_field') && strpos($key, '_') !== 0 && function_exists('get_field_object') && get_field_object($key, $p->ID)) update_field($key, $a['value'], $p->ID); // ACF-aware
        else update_post_meta($p->ID, $key, wp_slash($a['value']));
        return ['key' => $key, 'value' => get_post_meta($p->ID, $key, true)];
      }
      return ['key' => $key, 'value' => scmcp_redact($key, get_post_meta($p->ID, $key, true))];
    }]);

  scmcp_tool(['name' => 'revisions', 'title' => 'List or restore revisions', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'List saved revisions of a post/page, or restore one by passing restore=<revision id>.',
    'props' => ['id' => ['type' => 'integer'], 'restore' => ['type' => 'integer', 'description' => 'Revision ID to restore']],
    'run' => function ($a) {
      $p = scmcp_check_post_cap((int)$a['id']);
      if (!empty($a['restore'])) { $r = wp_restore_post_revision((int)$a['restore']); if (!$r) scmcp_fail('Could not restore that revision'); return ['restored_revision' => (int)$a['restore'], 'post' => scmcp_post_summary($p->ID)]; }
      return array_values(array_map(function ($r) { return ['revision_id' => $r->ID, 'date' => $r->post_modified, 'author' => get_the_author_meta('display_name', $r->post_author), 'title' => $r->post_title, 'chars' => strlen($r->post_content)]; }, wp_get_post_revisions($p->ID, ['posts_per_page' => 30])));
    }]);

  scmcp_tool(['name' => 'content_search_replace', 'title' => 'Search & replace in content', 'cap' => 'edit_others_posts', 'mode' => 'write',
    'req' => ['search'],
    'desc' => 'Find text in post/page titles, content and excerpts across the site. With dry_run=true (default) it only reports matches; with dry_run=false it replaces them (a revision is saved for each changed post).',
    'props' => ['search' => ['type' => 'string'], 'replace' => ['type' => 'string'], 'types' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Post types (default post, page)'],
                'regex' => ['type' => 'boolean'], 'case_sensitive' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean', 'description' => 'Default true'], 'limit' => ['type' => 'integer', 'description' => 'Max posts to change, default 200'],
                'confirm' => ['type' => 'boolean', 'description' => 'Needed when dry_run=false: set true only after the user approved the replacement shown in the dry run']],
    'run' => function ($a) {
      $s = (string)$a['search']; $rep = (string)scmcp_arg($a, 'replace', ''); $dry = scmcp_bool($a, 'dry_run', true);
      $regex = scmcp_bool($a, 'regex'); $cs = scmcp_bool($a, 'case_sensitive');
      if (!$dry) scmcp_require_confirm($a, 'replace text in many posts');
      if ($regex && @preg_match($s, '') === false) scmcp_fail('Invalid regex. Include delimiters, e.g. /old\s+text/i');
      $types = scmcp_list(scmcp_arg($a, 'types', ['post', 'page']));
      $ids = get_posts(['post_type' => $types, 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'posts_per_page' => -1, 'fields' => 'ids', 's' => $regex ? '' : $s]);
      $hits = []; $changed = 0; $limit = scmcp_int($a, 'limit', 200);
      foreach ($ids as $id) {
        $p = get_post($id); $upd = []; $n = 0;
        foreach (['post_title', 'post_content', 'post_excerpt'] as $f) {
          $v = $p->$f;
          if ($regex) { $nv = preg_replace($s, $rep, $v, -1, $c); }
          else { $nv = $cs ? str_replace($s, $rep, $v, $c) : str_ireplace($s, $rep, $v, $c); }
          if ($c) { $n += $c; $upd[$f] = $nv; }
        }
        if (!$n) continue;
        $hits[] = ['id' => $id, 'title' => get_the_title($id), 'matches' => $n, 'link' => get_permalink($id)];
        if (!$dry && $changed < $limit && current_user_can('edit_post', $id)) { $upd['ID'] = $id; wp_update_post(wp_slash($upd)); $changed++; }
      }
      return ['dry_run' => $dry, 'posts_matched' => count($hits), 'posts_changed' => $changed, 'matches' => array_slice($hits, 0, 300)];
    }]);

  // ── Taxonomies ──
  scmcp_tool(['name' => 'terms_list', 'title' => 'List categories/tags/terms', 'cap' => 'edit_posts',
    'desc' => 'List terms of a taxonomy (category, post_tag, product_cat, …). With no taxonomy, lists all taxonomies.',
    'props' => ['taxonomy' => ['type' => 'string'], 'search' => ['type' => 'string'], 'hide_empty' => ['type' => 'boolean'], 'per_page' => ['type' => 'integer']],
    'run' => function ($a) {
      if (empty($a['taxonomy'])) return array_values(array_map(function ($t) { return ['name' => $t->name, 'label' => $t->label, 'hierarchical' => $t->hierarchical, 'post_types' => $t->object_type, 'count' => (int)wp_count_terms(['taxonomy' => $t->name, 'hide_empty' => false])]; }, get_taxonomies(['show_ui' => true], 'objects')));
      $terms = scmcp_wp(get_terms(['taxonomy' => $a['taxonomy'], 'hide_empty' => scmcp_bool($a, 'hide_empty'), 'search' => scmcp_arg($a, 'search', ''), 'number' => scmcp_per_page($a, 100, 500)]));
      return array_map(function ($t) { return ['id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'parent' => $t->parent, 'count' => $t->count, 'description' => $t->description, 'link' => get_term_link($t)]; }, $terms);
    }]);

  scmcp_tool(['name' => 'term_save', 'title' => 'Create or update a term', 'cap' => 'manage_categories', 'mode' => 'write', 'req' => ['taxonomy'],
    'desc' => 'Create a category/tag/term (no id) or update one (id). Can set name, slug, description, parent.',
    'props' => ['taxonomy' => ['type' => 'string'], 'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'slug' => ['type' => 'string'], 'description' => ['type' => 'string'], 'parent' => ['type' => 'integer']],
    'run' => function ($a) {
      $args = array_filter(['slug' => $a['slug'] ?? null, 'description' => $a['description'] ?? null, 'parent' => $a['parent'] ?? null], function ($v) { return $v !== null; });
      if (!empty($a['id'])) { if (isset($a['name'])) $args['name'] = $a['name']; $r = scmcp_wp(wp_update_term((int)$a['id'], $a['taxonomy'], $args)); }
      else { if (empty($a['name'])) scmcp_fail('name is required to create a term'); $r = scmcp_wp(wp_insert_term($a['name'], $a['taxonomy'], $args)); }
      $t = get_term($r['term_id'], $a['taxonomy']);
      return ['id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'parent' => $t->parent];
    }]);

  scmcp_tool(['name' => 'term_delete', 'title' => 'Delete a term', 'cap' => 'manage_categories', 'mode' => 'danger', 'gate' => 'allow_delete', 'req' => ['taxonomy', 'id'],
    'desc' => 'Delete a category/tag/term. Posts keep existing; they just lose this term.', 'props' => ['taxonomy' => ['type' => 'string'], 'id' => ['type' => 'integer']],
    'run' => function ($a) { scmcp_wp(wp_delete_term((int)$a['id'], $a['taxonomy'])); return ['deleted' => (int)$a['id']]; }]);

  scmcp_tool(['name' => 'post_set_terms', 'title' => 'Set terms on a post', 'cap' => 'edit_posts', 'mode' => 'write', 'req' => ['id', 'taxonomy', 'terms'],
    'desc' => 'Assign terms (names or IDs) of any taxonomy to a post. append=true keeps existing terms.',
    'props' => ['id' => ['type' => 'integer'], 'taxonomy' => ['type' => 'string'], 'terms' => ['type' => 'array', 'items' => ['type' => ['string', 'integer']]], 'append' => ['type' => 'boolean']],
    'run' => function ($a) { $p = scmcp_check_post_cap((int)$a['id']); scmcp_wp(wp_set_object_terms($p->ID, scmcp_resolve_terms($a['taxonomy'], $a['terms']), $a['taxonomy'], scmcp_bool($a, 'append'))); return ['terms' => wp_get_post_terms($p->ID, $a['taxonomy'], ['fields' => 'names'])]; }]);

  // ── Comments ──
  scmcp_tool(['name' => 'comments_list', 'title' => 'List comments', 'cap' => 'moderate_comments',
    'desc' => 'List comments, filtered by status (hold = awaiting moderation, approve, spam, trash, all) or post.',
    'props' => ['status' => ['type' => 'string', 'enum' => ['hold', 'approve', 'spam', 'trash', 'all']], 'post_id' => ['type' => 'integer'], 'search' => ['type' => 'string'], 'per_page' => ['type' => 'integer']],
    'run' => function ($a) {
      $c = get_comments(['status' => scmcp_arg($a, 'status', 'all'), 'post_id' => scmcp_int($a, 'post_id'), 'search' => scmcp_arg($a, 'search', ''), 'number' => scmcp_per_page($a, 30)]);
      return array_map(function ($c) { return ['id' => (int)$c->comment_ID, 'post_id' => (int)$c->comment_post_ID, 'post' => get_the_title($c->comment_post_ID), 'author' => $c->comment_author, 'email' => $c->comment_author_email, 'date' => $c->comment_date, 'status' => wp_get_comment_status($c), 'content' => $c->comment_content, 'parent' => (int)$c->comment_parent]; }, $c);
    }]);

  scmcp_tool(['name' => 'comment_moderate', 'title' => 'Approve/spam/trash comments', 'cap' => 'moderate_comments', 'mode' => 'write', 'req' => ['ids', 'action'],
    'desc' => 'Approve, unapprove (hold), mark spam, trash, or permanently delete comments.',
    'props' => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'action' => ['type' => 'string', 'enum' => ['approve', 'hold', 'spam', 'trash', 'delete']], 'confirm' => ['type' => 'boolean', 'description' => 'Needed for action=delete, after the user confirms']],
    'run' => function ($a) {
      $done = [];
      foreach (scmcp_list($a['ids']) as $id) {
        $id = (int)$id;
        if ($a['action'] === 'delete') { if (!scmcp_setting('allow_delete')) scmcp_fail('Deleting is switched off in settings'); scmcp_require_confirm($a, 'permanently delete comments'); $ok = wp_delete_comment($id, true); }
        else $ok = wp_set_comment_status($id, $a['action'] === 'approve' ? 'approve' : $a['action']);
        $done[] = ['id' => $id, 'ok' => (bool)$ok];
      }
      return $done;
    }]);

  scmcp_tool(['name' => 'comment_reply', 'title' => 'Reply to a comment', 'cap' => 'moderate_comments', 'mode' => 'write', 'req' => ['id', 'content'],
    'desc' => 'Post a reply to a comment as the connected user (also approves the parent comment).',
    'props' => ['id' => ['type' => 'integer'], 'content' => ['type' => 'string']],
    'run' => function ($a) {
      $c = get_comment((int)$a['id']); if (!$c) scmcp_fail('Comment not found');
      $u = wp_get_current_user();
      wp_set_comment_status($c->comment_ID, 'approve');
      $id = wp_insert_comment(['comment_post_ID' => $c->comment_post_ID, 'comment_parent' => $c->comment_ID, 'comment_content' => wp_kses_post($a['content']), 'user_id' => $u->ID, 'comment_author' => $u->display_name, 'comment_author_email' => $u->user_email, 'comment_approved' => 1]);
      return ['reply_id' => $id, 'link' => get_comment_link($id)];
    }]);
});
