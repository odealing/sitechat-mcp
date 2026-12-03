<?php
if (!defined('ABSPATH')) exit;

/**
 * Media ingestion pipeline: every way a file can reach WordPress ends here.
 *
 * Sources (see scmcp_source_normalize):
 *   - "https://…" public or temporary signed URL (S3/CloudFront/Azure SAS, ChatGPT download links, …)
 *   - ChatGPT Apps SDK file param      {download_url, file_id, mime_type?, file_name?}   (_meta["openai/fileParams"])
 *   - ChatGPT GPT Actions file ref     {download_link, id, name, mime_type}             (openaiFileIdRefs)
 *   - Upload link                      {upload_id}  bytes sent by PUT / multipart POST to a one-time URL
 *   - Base64                           {base64, filename, sha256?}  or a data: URI  (small files; model-typed, so checksummed)
 *   - Existing media                   {media_id} or an integer
 * A local path such as /mnt/data/x.png is NOT a source: no remote server can read it. It is refused
 * with an explanation of what the client can do instead.
 *
 * Pipeline: fetch → size/type validation (by content, not extension) → duplicate check (sha256, file id, source URL)
 *           → optional resize + WebP conversion → media library (filename, title, alt, caption, description)
 *           → attach to post / featured image / insert into content.
 */

const SCMCP_RASTER_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];

function scmcp_media_opt($k) {
  $d = ['media_webp' => true, 'media_quality' => 82, 'media_max_dim' => 2560, 'media_max_mb' => 20, 'media_base64_max_mb' => 8, 'upload_ttl' => 900, 'media_max_mp' => 40];
  $v = scmcp_setting($k, $d[$k] ?? null);
  return $v === null ? ($d[$k] ?? null) : $v;
}

/* ============================================================ upload links */

function scmcp_uploads_table() { global $wpdb; return $wpdb->prefix . 'scmcp_uploads'; }

function scmcp_tmp_dir() {
  $up = wp_upload_dir(null, false);
  $dir = trailingslashit($up['basedir']) . 'sitechat-tmp';
  if (!is_dir($dir)) {
    wp_mkdir_p($dir);
    @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
  }
  return $dir;
}

/** Create a one-time upload link. Returns the link details for the client. */
function scmcp_upload_session_create(array $a) {
  global $wpdb;
  scmcp_upload_cleanup();
  if (!current_user_can('upload_files')) scmcp_fail('This connection is not allowed to upload files.', 'forbidden');
  $pending = (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . scmcp_uploads_table() . " WHERE user_id=%d AND status='pending'", get_current_user_id()));
  if ($pending >= 50) scmcp_fail('Too many unused upload links. Use or let them expire (15 minutes) first.', 'too_many_uploads');
  $max = (int)round(scmcp_media_opt('media_max_mb') * MB_IN_BYTES);
  $size = (int)($a['size'] ?? 0);
  if ($size > $max) scmcp_fail('The file is ' . size_format($size) . '; this site accepts up to ' . size_format($max) . '.', 'file_too_large', 'Compress or resize the image first, or ask the site owner to raise the limit in Settings → SiteChat MCP → Controls → Media.');
  $sha = strtolower((string)($a['sha256'] ?? ''));
  if ($sha !== '' && !preg_match('/^[a-f0-9]{64}$/', $sha)) scmcp_fail('sha256 must be 64 hex characters.', 'bad_checksum');
  $token = wp_generate_password(48, false, false);
  $uid = 'up_' . strtolower(wp_generate_password(20, false, false));
  $ttl = max(60, (int)scmcp_media_opt('upload_ttl'));
  $wpdb->insert(scmcp_uploads_table(), [
    'upload_id' => $uid, 'token_hash' => hash('sha256', $token), 'user_id' => get_current_user_id(), 'client_id' => (string)($GLOBALS['scmcp_client_id'] ?? ''),
    'filename' => sanitize_file_name((string)($a['filename'] ?? 'upload')), 'mime' => sanitize_mime_type((string)($a['mime_type'] ?? '')), 'expected_size' => $size, 'sha256' => $sha,
    'status' => 'pending', 'path' => '', 'size' => 0, 'created' => current_time('mysql', true), 'expires' => time() + $ttl,
  ]);
  $url = rest_url(SCMCP_NS . '/upload/' . $token);
  return [
    'upload_id' => $uid,
    'upload_url' => $url,
    'expires_in_seconds' => $ttl,
    'max_bytes' => $max,
    'methods' => [
      'put' => ['method' => 'PUT', 'url' => $url, 'headers' => ['Content-Type' => ($a['mime_type'] ?? 'application/octet-stream')], 'body' => 'raw file bytes'],
      'multipart' => ['method' => 'POST', 'url' => $url, 'field' => 'file', 'content_type' => 'multipart/form-data'],
    ],
    'curl' => 'curl -fsS -X PUT --data-binary @"' . ($a['filename'] ?? 'image.png') . '" -H "Content-Type: ' . ($a['mime_type'] ?? 'application/octet-stream') . '" "' . $url . '"',
    'next' => 'After the upload succeeds, call media_upload (or publish_article) with {"upload_id": "' . $uid . '"}. The link works once and expires in ' . round($ttl / 60) . ' minutes. It needs no other credentials, so do not show it publicly.',
  ];
}

/** REST endpoint that receives the bytes for an upload link. */
function scmcp_upload_receive(WP_REST_Request $req) {
  global $wpdb;
  $fail = function ($code, $msg, $status) { return new WP_REST_Response(['ok' => false, 'code' => $code, 'error' => $msg], $status); };
  if (!scmcp_setting('enabled')) return $fail('disabled', 'SiteChat MCP is turned off on this site.', 503);
  if (function_exists('scmcp_license_entitled') && !scmcp_license_entitled()) return $fail('license_required', scmcp_license_state_info()['message'], 403);
  $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . scmcp_uploads_table() . ' WHERE token_hash=%s', hash('sha256', (string)$req['token'])));
  if (!$row) return $fail('invalid_link', 'This upload link is not valid.', 404);
  if ($row->status !== 'pending') return $fail('link_used', 'This upload link was already used. Create a new one with media_upload_link.', 409);
  if ((int)$row->expires < time()) return $fail('link_expired', 'This upload link expired. Create a new one with media_upload_link.', 410);
  $u = get_userdata($row->user_id);
  if (!$u || !user_can($u, 'upload_files')) return $fail('forbidden', 'The account that created this link can no longer upload files.', 403);
  $max = (int)round(scmcp_media_opt('media_max_mb') * MB_IN_BYTES);
  $dest = trailingslashit(scmcp_tmp_dir()) . bin2hex(random_bytes(16));
  // Claim the link atomically: a second concurrent request gets 409
  if ($wpdb->update(scmcp_uploads_table(), ['status' => 'receiving'], ['id' => $row->id, 'status' => 'pending']) !== 1) return $fail('link_used', 'This upload link is already being used.', 409);
  $size = 0;
  $files = $req->get_file_params();
  if (!empty($files['file'])) { // multipart/form-data
    $f = $files['file'];
    if (!empty($f['error'])) { $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); return $fail('upload_error', 'The upload failed on the server (PHP upload error ' . (int)$f['error'] . (in_array((int)$f['error'], [1, 2], true) ? ': file is larger than upload_max_filesize ' . ini_get('upload_max_filesize') . '; use PUT instead' : '') . ').', 400); }
    if ($f['size'] > $max) { $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); return $fail('file_too_large', 'File is larger than ' . size_format($max) . '.', 413); }
    if (!@move_uploaded_file($f['tmp_name'], $dest) && !@rename($f['tmp_name'], $dest)) { $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); return $fail('storage_error', 'The server could not store the file.', 500); }
    $size = filesize($dest);
    $name = $f['name'] ?? '';
  } else { // raw body (PUT or POST application/octet-stream), streamed with a size cap
    $in = fopen('php://input', 'rb'); $out = fopen($dest, 'wb');
    if (!$in || !$out) { $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); return $fail('storage_error', 'The server could not store the file.', 500); }
    while (!feof($in)) {
      $chunk = fread($in, 1048576);
      if ($chunk === false) break;
      $size += strlen($chunk);
      if ($size > $max) { fclose($in); fclose($out); @unlink($dest); $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); return $fail('file_too_large', 'File is larger than ' . size_format($max) . '.', 413); }
      fwrite($out, $chunk);
    }
    fclose($in); fclose($out);
    $name = '';
  }
  $reset = function () use ($wpdb, $row, $dest) { @unlink($dest); $wpdb->update(scmcp_uploads_table(), ['status' => 'pending'], ['id' => $row->id]); };
  if (!$size) { $reset(); return $fail('empty', 'No file data was received. Send the bytes as the request body (PUT) or as form field "file" (multipart POST).', 400); }
  if ((int)$row->expected_size && (int)$row->expected_size !== $size) { $reset(); return $fail('size_mismatch', "Received $size bytes but the link was created for {$row->expected_size}. The upload was incomplete; try again.", 400); }
  $sha = hash_file('sha256', $dest);
  if ($row->sha256 && !hash_equals($row->sha256, $sha)) { $reset(); return $fail('checksum_mismatch', 'The file does not match the sha256 given when the link was created; it was changed or corrupted in transit.', 400); }
  $mime = scmcp_sniff_mime($dest);
  $wpdb->update(scmcp_uploads_table(), ['status' => 'uploaded', 'path' => $dest, 'size' => $size, 'sha256' => $sha, 'mime' => $mime ?: $row->mime, 'filename' => $name !== '' ? sanitize_file_name($name) : $row->filename], ['id' => $row->id]);
  if (function_exists('scmcp_log')) { wp_set_current_user($u->ID); $GLOBALS['scmcp_client_id'] = $row->client_id; $GLOBALS['scmcp_log_kind'] = 'write'; scmcp_log('(file upload)', ['upload_id' => $row->upload_id, 'bytes' => $size, 'mime' => $mime], true, '', microtime(true)); }
  return new WP_REST_Response(['ok' => true, 'upload_id' => $row->upload_id, 'bytes' => $size, 'mime_type' => $mime, 'sha256' => $sha, 'next' => 'Call media_upload or publish_article with {"upload_id": "' . $row->upload_id . '"}.'], 200);
}

add_action('rest_api_init', function () {
  register_rest_route(SCMCP_NS, '/upload/(?P<token>[A-Za-z0-9]{48})', ['methods' => ['PUT', 'POST'], 'callback' => 'scmcp_upload_receive', 'permission_callback' => '__return_true']);
});

/** Remove expired / used upload files. */
function scmcp_upload_cleanup() {
  global $wpdb;
  $t = scmcp_uploads_table(); $dir = scmcp_tmp_dir();
  // expired, never imported: delete the file now, keep the row for a day (clear "expired" errors)
  foreach ($wpdb->get_results($wpdb->prepare("SELECT id, path FROM $t WHERE expires < %d AND status IN ('pending','receiving','uploaded')", time() - 60)) as $r) {
    if ($r->path && strpos($r->path, $dir) === 0) @unlink($r->path);
    $wpdb->update($t, ['status' => 'expired', 'path' => ''], ['id' => $r->id]);
  }
  // forget rows a day after they expired (used uploads stay findable through the media item's _scmcp_upload_id)
  $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE expires < %d", time() - DAY_IN_SECONDS));
}
add_action('scmcp_daily_cleanup', 'scmcp_upload_cleanup');

/* ============================================================ sources */

/** Turn whatever the client sent into a normalized source array. */
function scmcp_source_normalize($src) {
  if (is_int($src) || (is_string($src) && ctype_digit($src))) return ['kind' => 'media', 'id' => (int)$src];
  if (is_string($src)) {
    $s = trim($src);
    if (preg_match('#^data:([a-z0-9.+/-]+);base64,#i', $s)) return ['kind' => 'base64', 'data' => $s];
    if (preg_match('#^up_[a-z0-9]{20}$#', $s)) return ['kind' => 'upload', 'id' => $s];
    if (preg_match('#^https?://#i', $s) || strpos($s, '//') === 0) return ['kind' => 'url', 'url' => $s];
    scmcp_local_path_fail($s);
  }
  if (!is_array($src)) scmcp_fail('Unknown image source.', 'bad_source');
  if (!empty($src['media_id'])) return ['kind' => 'media', 'id' => (int)$src['media_id']];
  if (!empty($src['upload_id'])) return ['kind' => 'upload', 'id' => (string)$src['upload_id']];
  if (!empty($src['download_url']) || !empty($src['download_link'])) { // ChatGPT Apps file param / GPT Actions file ref
    $u = (string)($src['download_url'] ?? $src['download_link']);
    if (!preg_match('#^https?://#i', $u)) scmcp_local_path_fail($u);
    return ['kind' => 'url', 'url' => $u, 'file_id' => (string)($src['file_id'] ?? $src['id'] ?? ''), 'name' => (string)($src['file_name'] ?? $src['name'] ?? ''), 'mime' => (string)($src['mime_type'] ?? ''), 'from' => 'chatgpt'];
  }
  if (isset($src['file_id']) && empty($src['download_url'])) scmcp_fail('ChatGPT sent a file reference without a download URL (file_id ' . $src['file_id'] . '). This happens on some ChatGPT apps (e.g. mobile) or when the file is not shared with the app.', 'file_ref_without_url', 'Ask the user to attach the image in ChatGPT on the web and try again, or provide a public image URL.');
  if (!empty($src['base64'])) return ['kind' => 'base64', 'data' => (string)$src['base64'], 'name' => (string)($src['filename'] ?? ''), 'sha256' => (string)($src['sha256'] ?? '')];
  if (!empty($src['url'])) { $u = (string)$src['url']; if (!preg_match('#^(https?:)?//#i', $u)) scmcp_local_path_fail($u); return ['kind' => 'url', 'url' => $u]; }
  if (!empty($src['path'])) scmcp_local_path_fail((string)$src['path']);
  scmcp_fail('No image source given. Use one of: url, file (ChatGPT file), upload_id, base64 or media_id.', 'no_source');
}

function scmcp_local_path_fail($s) {
  scmcp_fail(
    "\"$s\" is a file path on the AI's computer or sandbox, not a web address. This WordPress server cannot read it.",
    'local_path_not_accessible',
    'Ways to send the file: (1) ChatGPT: pass the image in the "file" field of media_upload, or in "image_files" of publish_article; ChatGPT replaces it with a download link. (2) Claude desktop / Claude Code with the SiteChat plugin: site_upload_file with the path. (3) Any assistant that can run commands with internet access: call media_upload_link, upload the file to that link with curl, then call media_upload with the upload_id. (4) A public https image URL. (5) Small images: base64 with sha256.'
  );
}

/** Real MIME type from the file contents. */
function scmcp_sniff_mime($path) {
  $m = function_exists('wp_get_image_mime') ? wp_get_image_mime($path) : false;
  if ($m) return $m;
  if (function_exists('finfo_open')) { $f = finfo_open(FILEINFO_MIME_TYPE); $m = finfo_file($f, $path); finfo_close($f); if ($m) return $m; }
  return '';
}

/** Fetch the source into a temp file. Returns ['path','name','mime','sha256','source_url','file_id','cleanup'] or ['media_id'=>…]. */
function scmcp_source_fetch(array $s) {
  global $wpdb;
  switch ($s['kind']) {
    case 'media':
      $p = get_post($s['id']);
      if (!$p || $p->post_type !== 'attachment') scmcp_fail("Media {$s['id']} not found in the media library.", 'media_not_found');
      return ['media_id' => (int)$s['id']];
    case 'url':
      try { [$tmp, $mime, $name] = scmcp_download($s['url']); }
      catch (SCMCP_Error $e) {
        if (($s['from'] ?? '') === 'chatgpt' && preg_match('/HTTP (401|403|404|410)/', $e->getMessage())) scmcp_fail('The ChatGPT file link could not be downloaded (' . $e->getMessage() . '). ChatGPT file links expire after a few minutes.', 'chatgpt_link_expired', 'Call the tool again right away so ChatGPT creates a fresh link.');
        throw $e;
      }
      return ['path' => $tmp, 'name' => !empty($s['name']) ? sanitize_file_name($s['name']) : $name, 'mime' => $mime, 'sha256' => hash_file('sha256', $tmp), 'source_url' => $s['url'], 'file_id' => $s['file_id'] ?? '', 'cleanup' => true, 'from' => $s['from'] ?? 'url'];
    case 'upload':
      $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . scmcp_uploads_table() . ' WHERE upload_id=%s', $s['id']));
      if (!$row) {
        $mid = (int)$wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_scmcp_upload_id' AND meta_value=%s LIMIT 1", $s['id']));
        if ($mid && get_post($mid)) return ['media_id' => $mid, 'reused' => true];
        scmcp_fail("Upload {$s['id']} not found.", 'upload_not_found', 'Create a link with media_upload_link and upload the file to it first.');
      }
      if ($row->status === 'rejected') scmcp_fail("Upload {$s['id']} was refused earlier (not a valid image); it cannot be imported.", 'upload_rejected', 'Upload a valid JPEG, PNG, GIF, WebP or AVIF file to a new link.');
      if ($row->status === 'expired') scmcp_fail("Upload {$s['id']} expired before it was imported.", 'upload_expired', 'Create a new upload link and upload the file again.');
      if ((int)$row->user_id !== get_current_user_id()) scmcp_fail("Upload {$s['id']} belongs to another user.", 'forbidden');
      if ($row->status === 'pending' || $row->status === 'receiving') scmcp_fail("Nothing has been uploaded to {$s['id']} yet.", 'upload_pending', 'Send the file to the upload_url (PUT the bytes, or POST multipart field "file"), then call this again.');
      if ($row->status === 'used') { $mid = (int)$wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_scmcp_upload_id' AND meta_value=%s LIMIT 1", $row->upload_id)); if ($mid && get_post($mid)) return ['media_id' => $mid, 'reused' => true]; scmcp_fail("Upload {$s['id']} was already imported.", 'upload_used'); }
      if ((int)$row->expires < time() - 3600 || !$row->path || !file_exists($row->path)) scmcp_fail("Upload {$s['id']} expired.", 'upload_expired', 'Create a new upload link.');
      $tmp = wp_tempnam($row->filename ?: 'upload'); copy($row->path, $tmp);
      return ['path' => $tmp, 'name' => $row->filename, 'mime' => $row->mime, 'sha256' => $row->sha256, 'upload_row' => $row, 'cleanup' => true, 'from' => 'upload'];
    case 'base64':
      $data = preg_replace('#^data:[^;,]+;base64,#i', '', $s['data']);
      $data = preg_replace('#\s+#', '', $data);
      $maxB = (int)round(scmcp_media_opt('media_base64_max_mb') * MB_IN_BYTES);
      if (strlen($data) * 3 / 4 > $maxB) scmcp_fail('base64 data is larger than ' . size_format($maxB) . '. Large files typed out by an AI are unreliable.', 'base64_too_large', 'Use media_upload_link (upload with curl) or a public URL instead.');
      $bin = base64_decode($data, true);
      if ($bin === false || $bin === '') scmcp_fail('The base64 data is not valid (it may have been cut off or changed).', 'bad_base64', 'Prefer media_upload_link or a URL; base64 copied by an AI often gets corrupted.');
      $sha = hash('sha256', $bin);
      if (!empty($s['sha256']) && !hash_equals(strtolower($s['sha256']), $sha)) scmcp_fail('The base64 data does not match the sha256 checksum: it was corrupted while being copied. Nothing was saved.', 'checksum_mismatch', 'Use media_upload_link (upload with curl) or a public URL instead.');
      $tmp = wp_tempnam('b64'); file_put_contents($tmp, $bin);
      $name = sanitize_file_name($s['name'] ?? '') ?: 'image';
      return ['path' => $tmp, 'name' => $name, 'mime' => scmcp_sniff_mime($tmp), 'sha256' => $sha, 'cleanup' => true, 'from' => 'base64'];
  }
  scmcp_fail('Unknown image source.', 'bad_source');
}

/* ============================================================ validation & optimisation */

function scmcp_validate_file(array &$f, $images_only) {
  $max = (int)round(scmcp_media_opt('media_max_mb') * MB_IN_BYTES);
  $size = filesize($f['path']);
  if ($size > $max) scmcp_fail('The file is ' . size_format($size) . '; this site accepts up to ' . size_format($max) . '.', 'file_too_large', 'Compress or resize it first.');
  $mime = scmcp_sniff_mime($f['path']) ?: $f['mime'];
  $f['mime'] = $mime;
  if (preg_match('#^(text/html|application/xhtml|image/svg|application/x-(httpd-)?php|text/x-php|application/javascript|text/javascript)#', $mime)) {
    scmcp_fail("This file is $mime. Web pages, scripts and SVG files are not accepted as media.", 'unsupported_type', $mime === 'text/html' ? 'The URL points to a web page, not to the image file itself.' : '');
  }
  if ($images_only && !in_array($mime, SCMCP_RASTER_TYPES, true)) {
    if ($mime === 'image/svg+xml' || substr($mime, 0, 9) === 'text/html' || $mime === 'text/plain') scmcp_fail("This file is $mime, not a photo/raster image (JPEG, PNG, GIF, WebP, AVIF).", 'unsupported_type', $mime === 'image/svg+xml' ? 'SVG files can contain scripts and are not accepted.' : 'Check that the source is the image file itself.');
    scmcp_fail("Unsupported image type: " . ($mime ?: 'unknown') . '. Accepted: JPEG, PNG, GIF, WebP, AVIF.', 'unsupported_type');
  }
  $allowed = get_allowed_mime_types();
  if (!in_array($mime, $allowed, true)) scmcp_fail('WordPress does not allow uploading ' . ($mime ?: 'this file type') . '.', 'type_not_allowed');
  if (in_array($mime, SCMCP_RASTER_TYPES, true)) {
    $dim = @getimagesize($f['path']);
    if (!$dim && $mime !== 'image/avif') scmcp_fail('The image file is damaged or incomplete and cannot be opened.', 'corrupt_image', $f['from'] === 'base64' ? 'base64 copied by an AI is often corrupted: use an upload link or URL.' : '');
    if ($dim && ($dim[0] * $dim[1]) / 1e6 > scmcp_media_opt('media_max_mp')) scmcp_fail("The image is {$dim[0]}×{$dim[1]} px, more than " . scmcp_media_opt('media_max_mp') . ' megapixels.', 'image_too_big', 'Resize it before uploading.');
    $f['width'] = $dim[0] ?? null; $f['height'] = $dim[1] ?? null;
    // The header can be fine while the rest is missing (cut-off base64/uploads): decode the whole image once.
    if ($dim && $mime !== 'image/avif') {
      wp_raise_memory_limit('image');
      $need = $dim[0] * $dim[1] * 5 + 32 * MB_IN_BYTES; $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
      if ($limit <= 0 || $need < $limit - memory_get_usage()) {
        $ok = true;
        set_error_handler(function () use (&$ok) { $ok = false; return true; });
        try {
          $raw = file_get_contents($f['path']);
          if (function_exists('imagecreatefromstring') && $mime !== 'image/webp' || (function_exists('imagecreatefromstring') && function_exists('imagewebp'))) {
            $im = @imagecreatefromstring($raw);
            if ($im === false) $ok = false; else imagedestroy($im);
          } elseif (class_exists('Imagick')) { $x = new Imagick(); $x->readImageBlob($raw); $x->clear(); }
        } catch (Throwable $e) { $ok = false; }
        restore_error_handler();
        if (!$ok) scmcp_fail('The image file is damaged or incomplete (it could not be decoded).', 'corrupt_image', ($f['from'] ?? '') === 'base64' ? 'base64 typed out by an AI is often cut off or changed: use an upload link or a URL instead.' : 'Upload the complete file again.');
      }
    }
  }
}

/** Resize to the max dimension and convert to WebP when it helps. Updates $f in place, returns a note. */
function scmcp_optimize_image(array &$f, array $opt) {
  if (!in_array($f['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) return null; // GIF may be animated; AVIF already efficient
  $webp = $opt['webp'] ?? scmcp_media_opt('media_webp');
  $maxd = (int)($opt['max_dimension'] ?? scmcp_media_opt('media_max_dim'));
  $tooBig = $maxd > 0 && max((int)$f['width'], (int)$f['height']) > $maxd;
  $toWebp = $webp && $f['mime'] !== 'image/webp';
  if (!$tooBig && !$toWebp) return null;
  wp_raise_memory_limit('image');
  $need = (int)$f['width'] * (int)$f['height'] * 5 + 32 * MB_IN_BYTES;
  $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
  if ($limit > 0 && $need > $limit - memory_get_usage()) return 'skipped optimisation: not enough PHP memory for a ' . $f['width'] . '×' . $f['height'] . ' image';
  $ed = wp_get_image_editor($f['path']);
  if (is_wp_error($ed)) return 'skipped optimisation: ' . $ed->get_error_message();
  if ($toWebp && !$ed->supports_mime_type('image/webp')) { $toWebp = false; if (!$tooBig) return 'kept ' . $f['mime'] . ': the server image library cannot write WebP'; }
  if ($tooBig) { $r = $ed->resize($maxd, $maxd, false); if (is_wp_error($r)) return 'skipped resize: ' . $r->get_error_message(); }
  $ed->set_quality((int)($opt['quality'] ?? scmcp_media_opt('media_quality')));
  $outMime = $toWebp ? 'image/webp' : $f['mime'];
  $out = wp_tempnam('opt') . '.' . ($outMime === 'image/webp' ? 'webp' : ($outMime === 'image/png' ? 'png' : 'jpg'));
  $saved = $ed->save($out, $outMime);
  if (is_wp_error($saved)) return 'skipped optimisation: ' . $saved->get_error_message();
  $before = filesize($f['path']); $after = filesize($saved['path']);
  if (!$tooBig && $after >= $before) { @unlink($saved['path']); return 'kept original: WebP would not be smaller'; }
  @unlink($f['path']);
  $f['path'] = $saved['path']; $f['mime'] = $outMime; $f['width'] = $saved['width']; $f['height'] = $saved['height'];
  return trim(($tooBig ? "resized to {$saved['width']}×{$saved['height']}; " : '') . ($toWebp ? 'converted to WebP; ' : '') . size_format($before) . ' → ' . size_format($after), '; ');
}

/* ============================================================ import */

function scmcp_find_duplicate(array $f) {
  global $wpdb;
  $q = function ($k, $v) use ($wpdb) { return $v === '' ? 0 : (int)$wpdb->get_var($wpdb->prepare("SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id AND p.post_type='attachment' WHERE m.meta_key=%s AND m.meta_value=%s ORDER BY m.post_id DESC LIMIT 1", $k, $v)); };
  return $q('_scmcp_sha256', (string)($f['sha256'] ?? '')) ?: $q('_scmcp_source_file_id', (string)($f['file_id'] ?? ''));
}

/** Clean, SEO-friendly file name: explicit name > title > alt > original. */
function scmcp_media_filename($meta, $orig, $mime) {
  $base = '';
  foreach ([$meta['filename'] ?? '', $meta['title'] ?? '', $meta['alt'] ?? '', preg_replace('/\.[a-z0-9]{2,5}$/i', '', (string)$orig)] as $c) { if (trim((string)$c) !== '') { $base = (string)$c; break; } }
  $base = sanitize_title(preg_replace('/\.[a-z0-9]{2,5}$/i', '', (string)$base)) ?: 'image';
  $base = substr($base, 0, 80);
  $ext = scmcp_ext_for_mime($mime) ?: strtolower(pathinfo((string)$orig, PATHINFO_EXTENSION)) ?: 'bin';
  return $base . '.' . $ext;
}

/**
 * Import one file into the media library.
 * $meta: title, alt, caption, description, filename, post_id, optimize (bool), allow_duplicate (bool), images_only (bool)
 * Returns ['id','reused','optimized','source','media'=>summary].
 */
function scmcp_ingest($source, array $meta = []) {
  scmcp_admin_includes();
  if (!current_user_can('upload_files')) scmcp_fail('This connection is not allowed to upload files.', 'forbidden');
  $post_id = (int)($meta['post_id'] ?? 0);
  if ($post_id) { if (!get_post($post_id)) scmcp_fail("Post $post_id not found.", 'post_not_found'); if (!current_user_can('edit_post', $post_id)) scmcp_fail("Not allowed to edit post $post_id.", 'forbidden'); }
  $s = scmcp_source_normalize($source);
  // A URL already in this media library or imported before: reuse without downloading
  if ($s['kind'] === 'url' && empty($meta['allow_duplicate'])) {
    $id = scmcp_local_attachment($s['url']) ?: scmcp_imported_from($s['url']) ?: (!empty($s['file_id']) ? scmcp_find_duplicate(['file_id' => $s['file_id']]) : 0);
    if ($id) return scmcp_ingest_finish($id, $meta, true, null, $s['from'] ?? 'url');
  }
  $f = scmcp_source_fetch($s);
  if (!empty($f['media_id'])) return scmcp_ingest_finish($f['media_id'], $meta, !empty($f['reused']), null, $s['kind']);
  try {
    scmcp_validate_file($f, $meta['images_only'] ?? true);
    if (empty($meta['allow_duplicate']) && ($dup = scmcp_find_duplicate($f))) {
      if (!empty($f['upload_row'])) { global $wpdb; add_post_meta($dup, '_scmcp_upload_id', $f['upload_row']->upload_id); $wpdb->update(scmcp_uploads_table(), ['status' => 'used', 'path' => ''], ['id' => $f['upload_row']->id]); @unlink($f['upload_row']->path); }
      if (!empty($f['file_id']) && !get_post_meta($dup, '_scmcp_source_file_id', true)) update_post_meta($dup, '_scmcp_source_file_id', $f['file_id']);
      return scmcp_ingest_finish($dup, $meta, true, null, $f['from']);
    }
    $note = ($meta['optimize'] ?? true) ? scmcp_optimize_image($f, $meta) : null;
    $name = scmcp_media_filename($meta, $f['name'] ?? '', $f['mime']);
    $id = media_handle_sideload(['name' => $name, 'tmp_name' => $f['path'], 'type' => $f['mime']], $post_id, ($meta['title'] ?? '') !== '' ? $meta['title'] : null);
    if (is_wp_error($id)) scmcp_fail('WordPress refused the file: ' . $id->get_error_message(), 'wordpress_rejected');
    $f['path'] = '';
    update_post_meta($id, '_scmcp_sha256', $f['sha256']);
    if (!empty($f['file_id'])) update_post_meta($id, '_scmcp_source_file_id', $f['file_id']);
    if (!empty($f['source_url']) && ($f['from'] ?? '') === 'url') update_post_meta($id, '_scmcp_source_url', $f['source_url']);
    if (!empty($f['upload_row'])) { global $wpdb; update_post_meta($id, '_scmcp_upload_id', $f['upload_row']->upload_id); $wpdb->update(scmcp_uploads_table(), ['status' => 'used', 'path' => ''], ['id' => $f['upload_row']->id]); @unlink($f['upload_row']->path); }
    return scmcp_ingest_finish($id, $meta, false, $note, $f['from']);
  } catch (SCMCP_Error $e) {
    // A file that fails validation will never import: drop the uploaded copy right away
    if (!empty($f['upload_row']) && in_array($e->error_code, ['unsupported_type', 'type_not_allowed', 'corrupt_image', 'image_too_big', 'file_too_large'], true)) {
      global $wpdb; @unlink($f['upload_row']->path);
      $wpdb->update(scmcp_uploads_table(), ['status' => 'rejected', 'path' => ''], ['id' => $f['upload_row']->id]);
    }
    throw $e;
  } finally {
    if (!empty($f['cleanup']) && !empty($f['path']) && file_exists($f['path'])) @unlink($f['path']);
  }
}

/** Apply metadata and links to a (new or reused) media item. */
function scmcp_ingest_finish($id, array $meta, $reused, $note, $from) {
  $id = (int)$id;
  $u = ['ID' => $id];
  // A reused image may already be used elsewhere: only fill empty fields (an explicit media_id edits on purpose)
  $keep = $reused && $from !== 'media';
  $p = get_post($id);
  if (($meta['title'] ?? '') !== '' && (!$keep || $p->post_title === '' || $p->post_title === preg_replace('/\.[^.]+$/', '', wp_basename(get_attached_file($id))))) $u['post_title'] = sanitize_text_field($meta['title']);
  if (($meta['caption'] ?? '') !== '' && (!$keep || $p->post_excerpt === '')) $u['post_excerpt'] = wp_kses_post($meta['caption']);
  if (($meta['description'] ?? '') !== '' && (!$keep || $p->post_content === '')) $u['post_content'] = wp_kses_post($meta['description']);
  $post_id = (int)($meta['post_id'] ?? 0);
  if ($post_id && !get_post_field('post_parent', $id)) $u['post_parent'] = $post_id;
  if (count($u) > 1) wp_update_post(wp_slash($u));
  if (($meta['alt'] ?? '') !== '' && (!$keep || get_post_meta($id, '_wp_attachment_image_alt', true) === '')) update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($meta['alt']));
  return ['id' => $id, 'reused' => (bool)$reused, 'optimized' => $note, 'source' => $from, 'media' => scmcp_media_summary($id)];
}

/* ============================================================ placing images in posts */

/** Image markup for a post: a core/image block for block content, <figure> HTML otherwise. */
function scmcp_image_markup($id, array $o, $blocks) {
  $size = $o['size'] ?? 'large';
  $src = wp_get_attachment_image_url($id, $size) ?: wp_get_attachment_url($id);
  $alt = (string)($o['alt'] ?? get_post_meta($id, '_wp_attachment_image_alt', true));
  $cap = (string)($o['caption'] ?? '');
  $align = in_array($o['align'] ?? '', ['left', 'right', 'center', 'wide', 'full'], true) ? $o['align'] : '';
  $link = $o['link'] ?? '';
  $img = '<img src="' . esc_url($src) . '" alt="' . esc_attr($alt) . '" class="wp-image-' . (int)$id . '"/>';
  if ($link) $img = '<a href="' . esc_url($link) . '">' . $img . '</a>';
  $fig = '<figure class="wp-block-image' . ($align ? ' align' . $align : '') . ' size-' . esc_attr($size) . '">' . $img . ($cap !== '' ? '<figcaption class="wp-element-caption">' . wp_kses_post($cap) . '</figcaption>' : '') . '</figure>';
  if (!$blocks) return $fig;
  $attrs = ['id' => (int)$id, 'sizeSlug' => $size, 'linkDestination' => $link ? 'custom' : 'none'];
  if ($align) $attrs['align'] = $align;
  if ($link) $attrs['href'] = $link;
  return '<!-- wp:image ' . wp_json_encode($attrs, JSON_UNESCAPED_SLASHES) . ' -->' . "\n" . $fig . "\n" . '<!-- /wp:image -->';
}

/**
 * Insert markup into content. $where: end | start | after_paragraph:N | after_heading:N | placeholder (with $marker).
 * Returns [new_content, placed(bool)].
 */
function scmcp_insert_markup($content, $markup, $where, $marker = '') {
  $content = (string)$content;
  if ($where === 'placeholder' || $marker !== '') {
    $m = preg_quote($marker, '/');
    foreach (['/<!-- wp:paragraph[^>]*-->\s*<p[^>]*>\s*' . $m . '\s*<\/p>\s*<!-- \/wp:paragraph -->/i', '/<p[^>]*>\s*' . $m . '\s*<\/p>/i', '/' . $m . '/'] as $re) {
      if (preg_match($re, $content)) return [preg_replace($re, str_replace(['\\', '$'], ['\\\\', '\\$'], $markup), $content, 1), true];
    }
    return [$content, false];
  }
  if ($where === 'start') return [$markup . "\n\n" . $content, true];
  if (preg_match('/^after_(paragraph|heading):(\d+)$/', (string)$where, $w)) {
    $n = max(1, (int)$w[2]);
    $re = $w[1] === 'paragraph' ? '/<\/p>(\s*<!-- \/wp:paragraph -->)?/i' : '/<\/h[1-6]>(\s*<!-- \/wp:heading -->)?/i';
    if (preg_match_all($re, $content, $mm, PREG_OFFSET_CAPTURE) >= $n) {
      $at = $mm[0][$n - 1][1] + strlen($mm[0][$n - 1][0]);
      return [substr($content, 0, $at) . "\n\n" . $markup . "\n\n" . substr($content, $at), true];
    }
    return [rtrim($content) . "\n\n" . $markup, true]; // fewer paragraphs than asked: append
  }
  return [rtrim($content) . "\n\n" . $markup, true];
}

/** Insert an existing media item into a post's content and save it. */
function scmcp_place_in_post($post_id, $media_id, array $o) {
  $p = get_post($post_id);
  if (!$p) scmcp_fail("Post $post_id not found.", 'post_not_found');
  if (function_exists('scmcp_b_detect') && in_array(scmcp_b_detect($post_id), ['elementor', 'bricks', 'beaver', 'oxygen', 'divi', 'wpbakery', 'avada'], true)) scmcp_fail('This page is built with a page builder; inserting into its text would not show up.', 'page_builder_page', 'Use builder_add_section with an image widget (media_id ' . $media_id . ').');
  if (!wp_attachment_is_image($media_id)) scmcp_fail("Media $media_id is not an image.", 'not_an_image');
  $blocks = has_blocks($p->post_content) || $p->post_content === '';
  $where = (string)($o['position'] ?? 'end');
  [$new, $ok] = scmcp_insert_markup($p->post_content, scmcp_image_markup($media_id, $o, $blocks), $where, (string)($o['placeholder'] ?? ''));
  if (!$ok) scmcp_fail('Placeholder "' . $o['placeholder'] . '" not found in post ' . $post_id . '.', 'placeholder_not_found');
  scmcp_wp(wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $new]), true));
  return true;
}

/** ChatGPT Apps SDK file object schema (see developers.openai.com/apps-sdk/reference, "file params"). */
function scmcp_openai_file_schema() {
  return ['type' => 'object', 'properties' => ['download_url' => ['type' => 'string'], 'file_id' => ['type' => 'string'], 'mime_type' => ['type' => 'string'], 'file_name' => ['type' => 'string']], 'required' => ['download_url', 'file_id'], 'additionalProperties' => false];
}
