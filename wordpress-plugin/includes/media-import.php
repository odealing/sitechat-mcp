<?php
if (!defined('ABSPATH')) exit;

/**
 * Getting images into the media library and linking them to posts.
 *
 * - scmcp_download():  fetches a URL like a browser would, with clear errors (404, blocked, web page instead of image…)
 * - scmcp_sideload():  adds it to the media library (reusing an earlier import of the same URL), attached to a post
 * - scmcp_import_content_images(): finds <img> tags in post content that point outside the media library,
 *   imports them, rewrites the tags (src, wp-image-ID class, block id) and can set the featured image.
 */

function scmcp_ext_for_mime($mime) {
  $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif', 'image/svg+xml' => 'svg', 'image/bmp' => 'bmp', 'image/tiff' => 'tif', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico', 'image/heic' => 'heic',
          'application/pdf' => 'pdf', 'video/mp4' => 'mp4', 'audio/mpeg' => 'mp3', 'video/webm' => 'webm', 'application/zip' => 'zip'];
  if (function_exists('wp_get_default_extension_for_mime_type') && ($e = wp_get_default_extension_for_mime_type($mime))) return $e;
  return $map[$mime] ?? '';
}

/** Download a URL to a temp file. Returns [tmp_path, mime, file_name]. Fails with a message the AI can act on. */
function scmcp_download($url) {
  scmcp_admin_includes();
  $url = trim(html_entity_decode((string)$url, ENT_QUOTES));
  if (strpos($url, '//') === 0) $url = 'https:' . $url;
  if (!preg_match('#^https?://#i', $url)) scmcp_fail("\"$url\" is not a web address. Give a full image URL starting with https://, or upload the file as base64.");
  $tmp = wp_tempnam(wp_basename(wp_parse_url($url, PHP_URL_PATH) ?: 'image'));
  $r = wp_safe_remote_get($url, [
    'timeout' => 60, 'redirection' => 5, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => 64 * MB_IN_BYTES,
    // Many image hosts and CDNs refuse requests that don't look like a browser.
    'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36 SiteChat-MCP/' . SCMCP_VERSION,
    'headers' => ['Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8', 'Accept-Language' => 'en'],
  ]);
  if (is_wp_error($r)) {
    @unlink($tmp);
    $m = $r->get_error_message();
    if (stripos($m, 'valid URL') !== false) scmcp_fail("Can't download $url: WordPress only fetches public web addresses, and this server could not look this one up. Check the address, or upload the file as base64.");
    scmcp_fail("Couldn't download $url: $m");
  }
  $code = (int)wp_remote_retrieve_response_code($r);
  if ($code === 404 || $code === 410) { @unlink($tmp); scmcp_fail("Image not found (HTTP $code) at $url. The address may be wrong or made up: use the exact URL of an existing image, or upload the file."); }
  if ($code === 401 || $code === 403 || $code === 429) { @unlink($tmp); scmcp_fail("The image host refused the download (HTTP $code) for $url. It blocks automatic downloads: save the image and upload it as a file, or use another image."); }
  if ($code < 200 || $code >= 300) { @unlink($tmp); scmcp_fail("Download failed (HTTP $code) for $url."); }
  $size = @filesize($tmp);
  if (!$size) { @unlink($tmp); scmcp_fail("The download from $url was empty."); }
  $type = strtolower(trim(explode(';', (string)wp_remote_retrieve_header($r, 'content-type'))[0]));
  $head = (string)@file_get_contents($tmp, false, null, 0, 512);
  if ($type === 'text/html' || preg_match('/^\s*(<!doctype html|<html|<head|<body)/i', $head)) {
    @unlink($tmp);
    scmcp_fail("$url is a web page, not an image file. Use the direct image address (it usually ends in .jpg, .png or .webp; in a browser: right-click the image → Copy image address).");
  }
  $real = function_exists('wp_get_image_mime') ? wp_get_image_mime($tmp) : false;
  $mime = $real ?: ($type ?: 'application/octet-stream');
  // File name: from the URL path, with an extension that matches what was really downloaded
  $name = sanitize_file_name(rawurldecode(wp_basename(wp_parse_url($url, PHP_URL_PATH) ?: '')));
  $name = preg_replace('/\.(php\d?|phtml|phar|cgi|pl|asp|aspx|jsp)$/i', '', $name);
  $ext = scmcp_ext_for_mime($mime);
  $base = preg_replace('/\.[a-z0-9]{2,5}$/i', '', $name) ?: 'image';
  $cur = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  if ($ext && $cur !== $ext && !($ext === 'jpg' && in_array($cur, ['jpeg', 'jpe'], true)) && !($ext === 'tif' && $cur === 'tiff')) $name = $base . '.' . $ext;
  elseif (!$cur) $name = $base . '.bin';
  return [$tmp, $mime, substr($name, -120)];
}

/** Attachment id for a URL that already points into this site's media library (any size), or 0. */
function scmcp_local_attachment($url) {
  $up = wp_get_upload_dir();
  $u = preg_replace('/\?.*$/', '', (string)$url);
  if (strpos($u, '//') === 0) $u = (is_ssl() ? 'https:' : 'http:') . $u;
  $norm = function ($x) { return preg_replace('#^https?://#', '//', $x); };
  if (strpos($norm($u), $norm($up['baseurl'])) !== 0) return 0;
  $id = attachment_url_to_postid($u);
  if (!$id) $id = attachment_url_to_postid(preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $u)); // resized copy
  if (!$id) $id = attachment_url_to_postid(preg_replace('/-scaled(\.[a-z0-9]+)$/i', '$1', $u));
  return (int)$id;
}

/** Media item previously imported from exactly this URL, or 0. */
function scmcp_imported_from($url) {
  global $wpdb;
  return (int)$wpdb->get_var($wpdb->prepare("SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id AND p.post_type='attachment' WHERE m.meta_key='_scmcp_source_url' AND m.meta_value=%s ORDER BY m.post_id DESC LIMIT 1", $url));
}

/**
 * Put a file from a URL into the media library and return its id.
 * Reuses the existing item when the URL is already in the library or was imported before (no duplicates).
 */
function scmcp_sideload($url, $post_id = 0, $title = '', $alt = '', $reuse = true) {
  scmcp_admin_includes();
  $post_id = (int)$post_id;
  if ($post_id && !get_post($post_id)) scmcp_fail("Post $post_id not found, so the image can't be attached to it.");
  if ($reuse && ($id = scmcp_local_attachment($url) ?: scmcp_imported_from($url))) {
    if ($alt !== '' && !get_post_meta($id, '_wp_attachment_image_alt', true)) update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($alt));
    if ($post_id && !get_post_field('post_parent', $id)) wp_update_post(['ID' => $id, 'post_parent' => $post_id]);
    return $id;
  }
  [$tmp, $mime, $name] = scmcp_download($url);
  $id = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp, 'type' => $mime], $post_id, $title !== '' ? $title : null);
  if (is_wp_error($id)) {
    @unlink($tmp);
    $m = $id->get_error_message();
    if (stripos($m, 'file type') !== false) $m = "WordPress doesn't allow this file type ($mime) from $url. Images (jpg, png, gif, webp), PDFs, audio and video are allowed.";
    scmcp_fail($m);
  }
  update_post_meta($id, '_scmcp_source_url', $url);
  if ($alt !== '') update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($alt));
  return (int)$id;
}

/** Set the featured image and fail loudly if WordPress refuses. */
function scmcp_set_featured($post_id, $media_id) {
  if (!get_post($post_id)) scmcp_fail("Post $post_id not found.");
  if (!wp_attachment_is_image($media_id)) scmcp_fail("Media $media_id is not an image, so it can't be the featured image.");
  if (!post_type_supports(get_post_type($post_id), 'thumbnail')) add_post_type_support(get_post_type($post_id), 'thumbnail');
  if ((int)get_post_thumbnail_id($post_id) === (int)$media_id) return true;
  if (!set_post_thumbnail($post_id, $media_id)) scmcp_fail("WordPress could not set media $media_id as the featured image of post $post_id.");
  return true;
}

/**
 * Import every image in $content that is not already in the media library.
 * Returns ['content' => new content, 'imported' => [...], 'failed' => [...], 'first_id' => id|0].
 */
function scmcp_import_content_images($post_id, $content) {
  $imported = []; $failed = []; $first = 0; $seen = [];
  $new = preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($post_id, &$imported, &$failed, &$first, &$seen) {
    $tag = $m[0];
    if (!preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag, $s)) return $tag;
    $src = html_entity_decode($s[2], ENT_QUOTES);
    if ($src === '' || stripos($src, 'data:') === 0) return $tag;
    $alt = preg_match('/\salt\s*=\s*(["\'])(.*?)\1/i', $tag, $al) ? html_entity_decode($al[2], ENT_QUOTES) : '';
    try {
      $local = scmcp_local_attachment($src);
      $id = $seen[$src] ?? ($local ?: scmcp_sideload($src, $post_id, '', $alt));
      $seen[$src] = $id;
    } catch (SCMCP_Error $e) { $failed[] = ['src' => $src, 'error' => $e->getMessage()]; return $tag; }
    if (!$first && wp_attachment_is_image($id)) $first = $id;
    $url = $local ? $src : (wp_get_attachment_image_url($id, 'large') ?: wp_get_attachment_url($id));
    if (!$local) $imported[] = ['src' => $src, 'id' => $id, 'url' => $url];
    $tag = preg_replace('/\ssrc\s*=\s*(["\']).*?\1/i', ' src="' . esc_url($url) . '"', $tag, 1);
    $tag = preg_replace('/\s(srcset|sizes)\s*=\s*(["\']).*?\2/i', '', $tag); // pointed at the old host
    if (!preg_match('/wp-image-\d+/', $tag)) {
      $tag = preg_match('/\sclass\s*=\s*(["\'])(.*?)\1/i', $tag)
        ? preg_replace('/\sclass\s*=\s*(["\'])(.*?)\1/i', ' class="$2 wp-image-' . $id . '"', $tag, 1)
        : preg_replace('/^<img\b/i', '<img class="wp-image-' . $id . '"', $tag);
    }
    return $tag;
  }, (string)$content);

  // Block editor: give core/image blocks their media id so the editor treats them as library images
  if ($new !== $content && strpos($new, '<!-- wp:image') !== false && function_exists('parse_blocks')) {
    $blocks = parse_blocks($new);
    $walk = function (&$list) use (&$walk) {
      foreach ($list as &$b) {
        if (($b['blockName'] ?? '') === 'core/image' && preg_match('/wp-image-(\d+)/', $b['innerHTML'], $mm) && (int)($b['attrs']['id'] ?? 0) !== (int)$mm[1]) {
          $b['attrs'] = ['id' => (int)$mm[1]] + (array)$b['attrs'];
        }
        if (!empty($b['innerBlocks'])) $walk($b['innerBlocks']);
      }
    };
    $walk($blocks);
    $new = serialize_blocks($blocks);
  }
  return ['content' => $new, 'imported' => $imported, 'failed' => $failed, 'first_id' => $first];
}

/** Run the import on a saved post, save the new content and optionally set the featured image. */
function scmcp_import_post_images($post_id, $set_featured = true) {
  $content = (string)get_post_field('post_content', $post_id);
  if (stripos($content, '<img') === false) return ['imported' => [], 'failed' => [], 'featured' => null];
  $r = scmcp_import_content_images($post_id, $content);
  if ($r['content'] !== $content) scmcp_wp(wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $r['content']]), true));
  $featured = null;
  if ($set_featured && $r['first_id'] && !has_post_thumbnail($post_id)) { scmcp_set_featured($post_id, $r['first_id']); $featured = $r['first_id']; }
  return ['imported' => $r['imported'], 'failed' => $r['failed'], 'featured' => $featured];
}
