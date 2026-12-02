<?php
if (!defined('ABSPATH')) exit;

/**
 * publish_article: one call for the whole publishing workflow.
 * Post is created (or updated) as a draft first; images are imported and placed; featured image and SEO are set;
 * only then is the requested status applied. If an image fails, the post stays a draft (unless on_image_error=skip)
 * and the response says exactly what failed, so nothing half-finished goes live.
 */

add_action('scmcp_register_tools', function () {
  global $scmcp_post_fields;

  $imageItem = ['type' => 'object', 'properties' => [
    'file_index' => ['type' => 'integer', 'description' => 'ChatGPT: index into image_files (0 = first)'],
    'url' => ['type' => 'string', 'description' => 'Direct https image URL (signed/temporary URLs are fine)'],
    'upload_id' => ['type' => 'string', 'description' => 'From media_upload_link after uploading'],
    'media_id' => ['type' => 'integer', 'description' => 'An image already in the media library'],
    'base64' => ['type' => 'string', 'description' => 'Small images only, with sha256'], 'sha256' => ['type' => 'string'],
    'key' => ['type' => 'string', 'description' => 'Placeholder key: the content contains [[image:KEY]] where this image goes'],
    'placement' => ['type' => 'string', 'description' => 'placeholder (default when [[image:KEY]] or [[image:N]] is in the content), end, start, after_paragraph:N, after_heading:N, or none (featured image only)'],
    'featured' => ['type' => 'boolean', 'description' => 'Use as featured image'],
    'filename' => ['type' => 'string', 'description' => 'SEO file name without extension'],
    'title' => ['type' => 'string'], 'alt' => ['type' => 'string', 'description' => 'Alt text (recommended)'], 'caption' => ['type' => 'string'], 'description' => ['type' => 'string'],
    'size' => ['type' => 'string', 'enum' => ['medium', 'medium_large', 'large', 'full']], 'align' => ['type' => 'string', 'enum' => ['left', 'right', 'center', 'wide', 'full']], 'link' => ['type' => 'string'],
  ], 'additionalProperties' => false];

  scmcp_tool(['name' => 'publish_article', 'title' => 'Publish an article with images', 'cap' => 'edit_posts', 'mode' => 'write', 'module' => 'content', 'req' => ['title', 'content'],
    'desc' => 'Complete publishing workflow in one call: creates (or with id, updates) a post/page, imports its images into the media library (ChatGPT image_files incl. generated images, URLs, upload_ids, media ids, small base64), places them in the content at [[image:KEY]] / [[image:N]] placeholders or positions, sets the featured image, alt texts, captions, categories, tags and SEO, then applies the status (e.g. publish). Images inside the content that point to other sites are imported too. If any image fails the post is kept as a draft (on_image_error=skip publishes without it) and every failure is explained. Write image placeholders like [[image:hero]] on their own line in the content.',
    'defs' => ['OpenAIFile' => scmcp_openai_file_schema()],
    'meta' => ['openai/fileParams' => ['image_files']],
    'props' => [
      'id' => ['type' => 'integer', 'description' => 'Update this existing post instead of creating one'],
      'type' => ['type' => 'string', 'description' => 'post (default), page or a custom post type'],
      'image_files' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/OpenAIFile'], 'description' => 'ChatGPT: images from the conversation (uploaded or generated). Refer to them in images[].file_index.'],
      'images' => ['type' => 'array', 'items' => $imageItem, 'description' => 'Images to add, with their source and metadata. If omitted, every image_files entry is used in order.'],
      'featured_from_content' => ['type' => 'boolean', 'description' => 'Default true: no image marked featured → the first image becomes featured'],
      'import_external_images' => ['type' => 'boolean', 'description' => 'Default true: <img> tags in content pointing to other sites are imported'],
      'on_image_error' => ['type' => 'string', 'enum' => ['draft', 'skip'], 'description' => 'draft (default): keep the post as draft if any image fails. skip: publish without the failed images.'],
    ] + array_diff_key($scmcp_post_fields, array_flip(['featured_image', 'import_images', 'featured_from_content'])),
    'run' => 'scmcp_publish_article']);
});

function scmcp_publish_article(array $a) {
  $type = (string)($a['type'] ?? ($a['id'] ?? 0 ? get_post_type((int)$a['id']) : 'post'));
  $pto = get_post_type_object($type);
  if (!$pto) scmcp_fail("Unknown post type: $type", 'bad_post_type');
  $want = (string)($a['status'] ?? 'draft');
  if (in_array($want, ['publish', 'future'], true) && !current_user_can($pto->cap->publish_posts)) scmcp_fail('This account may not publish ' . $pto->label . '.', 'forbidden');
  $warnings = [];

  // 1. Save as draft first (create or update), without the automatic content image import
  $base = $a; $base['status'] = 'draft'; $base['import_images'] = false; unset($base['date'], $base['seo']);
  if (!empty($a['id'])) {
    $p = scmcp_check_post_cap((int)$a['id']);
    if (!in_array($p->post_status, ['draft', 'pending', 'auto-draft'], true)) unset($base['status']); // don't unpublish a live post while working
    $id = scmcp_apply_post_fields($p->ID, $base, false);
  } else {
    $base['type'] = $type;
    $id = scmcp_apply_post_fields(0, $base, true);
  }
  $content = (string)get_post_field('post_content', $id);
  $blocks = has_blocks($content);

  // 2. Images
  $files = array_values((array)($a['image_files'] ?? []));
  $items = isset($a['images']) && is_array($a['images']) ? array_values($a['images']) : array_map(function ($i) { return ['file_index' => $i]; }, array_keys($files));
  $results = []; $failed = []; $featured = 0; $first = 0;
  foreach ($items as $n => $img) {
    $img = (array)$img; $label = $img['key'] ?? (string)($n + 1);
    try {
      if (isset($img['file_index'])) { if (!isset($files[(int)$img['file_index']])) scmcp_fail('image_files has no entry ' . (int)$img['file_index'] . '.', 'bad_file_index'); $src = $files[(int)$img['file_index']]; }
      elseif (!empty($img['upload_id'])) $src = ['upload_id' => $img['upload_id']];
      elseif (!empty($img['media_id'])) $src = ['media_id' => (int)$img['media_id']];
      elseif (!empty($img['url'])) $src = ['url' => $img['url']];
      elseif (!empty($img['base64'])) $src = ['base64' => $img['base64'], 'filename' => $img['filename'] ?? '', 'sha256' => $img['sha256'] ?? ''];
      else scmcp_fail('No source for this image (give file_index, url, upload_id, media_id or base64).', 'no_source');
      if (empty($img['alt'])) $warnings[] = "Image $label has no alt text.";
      $r = scmcp_ingest($src, ['post_id' => $id, 'filename' => $img['filename'] ?? '', 'title' => $img['title'] ?? '', 'alt' => $img['alt'] ?? '', 'caption' => $img['caption'] ?? '', 'description' => $img['description'] ?? '', 'images_only' => true]);
      if (!wp_attachment_is_image($r['id'])) scmcp_fail("Media {$r['id']} is not an image.", 'not_an_image');
      // placement
      $markers = array_filter(['[[image:' . ($img['key'] ?? '') . ']]', '[[image:' . ($n + 1) . ']]'], function ($m) use ($content) { return $m !== '[[image:]]' && strpos($content, $m) !== false; });
      $placement = (string)($img['placement'] ?? ($markers ? 'placeholder' : (!empty($img['featured']) ? 'none' : 'end')));
      $placed = false;
      if ($placement !== 'none') {
        $markup = scmcp_image_markup($r['id'], ['size' => $img['size'] ?? 'large', 'align' => $img['align'] ?? '', 'caption' => $img['caption'] ?? '', 'link' => $img['link'] ?? '', 'alt' => $img['alt'] ?? null], $blocks || $content === '');
        if ($placement === 'placeholder') {
          if (!$markers) scmcp_fail('Placeholder [[image:' . ($img['key'] ?? ($n + 1)) . ']] is not in the content.', 'placeholder_not_found');
          [$content, $placed] = scmcp_insert_markup($content, $markup, 'placeholder', reset($markers));
        } else [$content, $placed] = scmcp_insert_markup($content, $markup, $placement);
      }
      if (!empty($img['featured']) && !$featured) $featured = $r['id'];
      if (!$first) $first = $r['id'];
      $results[] = ['image' => $label, 'media_id' => $r['id'], 'url' => $r['media']['url'], 'reused_existing' => $r['reused'], 'optimized' => $r['optimized'], 'placed' => $placed ? $placement : 'not in content', 'featured' => false];
    } catch (SCMCP_Error $e) {
      $failed[] = ['image' => $label] + $e->payload();
    }
  }
  // leftover placeholders would show as text: remove them
  $content = preg_replace(['/<!-- wp:paragraph[^>]*-->\s*<p[^>]*>\s*\[\[image:[^\]]*\]\]\s*<\/p>\s*<!-- \/wp:paragraph -->/i', '/<p[^>]*>\s*\[\[image:[^\]]*\]\]\s*<\/p>/i', '/\[\[image:[^\]]*\]\]/'], '', $content, -1, $left);
  if ($left) $warnings[] = "$left image placeholder(s) had no image and were removed.";
  scmcp_wp(wp_update_post(wp_slash(['ID' => $id, 'post_content' => $content]), true));

  // 3. Images already written into the content as <img src="https://other-site/...">
  $ext = null;
  if (scmcp_bool($a, 'import_external_images', true)) {
    $ext = scmcp_import_post_images($id, false);
    foreach ($ext['failed'] as $f) $failed[] = ['image' => $f['src'], 'error' => $f['error'], 'code' => 'content_image_failed'];
    if (!$first && !empty($ext['imported'])) $first = (int)$ext['imported'][0]['id'];
  }

  // SEO: never let a missing SEO plugin stop the article
  if (!empty($a['seo']) && is_array($a['seo'])) {
    try { scmcp_seo_set($id, $a['seo']); }
    catch (SCMCP_Error $e) {
      if (!empty($a['seo']['description']) && !has_excerpt($id)) wp_update_post(wp_slash(['ID' => $id, 'post_excerpt' => sanitize_text_field($a['seo']['description'])]));
      $warnings[] = 'SEO fields not saved: ' . $e->getMessage() . (!empty($a['seo']['description']) ? ' The description was used as the excerpt.' : '');
    }
  }

  // 4. Featured image
  if (!$featured && scmcp_bool($a, 'featured_from_content', true) && !has_post_thumbnail($id)) $featured = $first;
  if ($featured) { scmcp_set_featured($id, $featured); foreach ($results as &$x) if ($x['media_id'] === $featured) $x['featured'] = true; unset($x); }

  // 5. Final status
  $final = 'draft';
  $mode = (string)($a['on_image_error'] ?? 'draft');
  if ($failed && $mode !== 'skip' && $want !== 'draft') {
    $warnings[] = 'Kept as draft because ' . count($failed) . ' image(s) failed. Fix them (or call again with on_image_error=skip) to publish.';
    $final = get_post_status($id);
  } else {
    $u = ['ID' => $id, 'post_status' => $want];
    if (!empty($a['date'])) { $u['post_date'] = $a['date']; $u['post_date_gmt'] = get_gmt_from_date($a['date']); $u['edit_date'] = true; }
    if ($want !== get_post_status($id) || !empty($a['date'])) scmcp_wp(wp_update_post(wp_slash($u), true));
    $final = get_post_status($id);
  }
  if (function_exists('scmcp_purge') && $final === 'publish') { try { scmcp_purge('post', $id); } catch (Throwable $e) {} }

  $t = get_post_thumbnail_id($id);
  return [
    'post' => scmcp_post_summary($id),
    'status' => $final,
    'published' => $final === 'publish',
    'link' => get_permalink($id),
    'edit_link' => get_edit_post_link($id, 'raw'),
    'featured_image' => $t ? ['id' => (int)$t, 'url' => wp_get_attachment_url($t)] : null,
    'images' => $results,
    'content_images_imported' => $ext ? $ext['imported'] : [],
    'images_failed' => $failed,
    'warnings' => $warnings,
    'seo' => function_exists('scmcp_seo_get') ? scmcp_seo_get($id) : null,
  ];
}
