<?php
/**
 * End-to-end tests of the media upload pipeline against a REAL WordPress (tests/real-wp/setup.sh).
 * Usage: php upload-pipeline-test.php http://localhost:8080 <key> <wp-dir>
 * The test site needs wp/test-images/signed.php (temporary signed links, like ChatGPT file links)
 * and the mu-plugin sitechat-test-fatal.php; setup.sh installs both.
 */
[$_, $site, $key, $wpdir] = $argv + [null, 'http://localhost:8080', '', '/tmp/sitechat-realwp'];
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . substr(is_string($i) ? $i : json_encode($i, JSON_UNESCAPED_SLASHES), 0, 700) . "\n"; } }
function http($method, $url, $body = null, $headers = [], $multipart = null) {
  $ch = curl_init($url);
  $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 180, CURLOPT_HTTPHEADER => $headers];
  if ($multipart !== null) $o[CURLOPT_POSTFIELDS] = $multipart; elseif ($body !== null) $o[CURLOPT_POSTFIELDS] = $body;
  curl_setopt_array($ch, $o);
  $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  return [$code, $r];
}
function rpc($method, $params = [], $k = null) {
  global $site, $key;
  [$code, $r] = http('POST', "$site/index.php?rest_route=/sitechat/v1/mcp", json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params ?: new stdClass()]), ['Authorization: Bearer ' . ($k ?? $key), 'Content-Type: application/json']);
  return [$code, json_decode($r, true), $r];
}
function call($tool, $args = [], $k = null) {
  [$code, $d, $raw] = rpc('tools/call', ['name' => $tool, 'arguments' => $args ?: new stdClass()], $k);
  $res = $d['result'] ?? null;
  $p = json_decode($res['content'][0]['text'] ?? 'null', true);
  return [!empty($res['isError']), $p ?? ($res['content'][0]['text'] ?? $raw), $code];
}
function signed($file, $ttl = 300) { global $site; $exp = time() + $ttl; return "$site/test-images/signed.php?f=$file&exp=$exp&sig=" . hash_hmac('sha256', "$file|$exp", 'test-secret'); }
function wp_eval($php) { global $wpdir; return shell_exec('cd ' . escapeshellarg($wpdir) . ' && php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"]="localhost:8080"; require "wp/wp-load.php"; ' . $php) . ' 2>&1'); }
function post($id) { return call('post_get', ['id' => $id])[1]; }
$img = "$wpdir/wp/test-images";
$run = substr(md5(microtime()), 0, 6);
// Unique bytes per run (data after the PNG/JPEG end marker is ignored by decoders), so duplicate detection
// from earlier runs doesn't change what this run tests.
foreach (['generated-image.png', 'generated-2.png', 'photo3.jpg', 'big.png'] as $fx) { $c = file_get_contents("$img/$fx"); file_put_contents("$img/" . preg_replace('/\.(\w+)$/', "-$run.$1", $fx), $c . "run:$run"); }
$G1 = "generated-image-$run.png"; $G2 = "generated-2-$run.png"; $P3 = "photo3-$run.jpg"; $BIG = "big-$run.png";
$newPost = function ($title, $content = '<p>First paragraph.</p><p>Second paragraph.</p>') { return call('post_create', ['title' => $title, 'content' => $content])[1]['created']['id']; };

echo "ChatGPT file params (Apps SDK)\n";
$p1 = $newPost("Arch $run");
$fid = "file_$run";
[$e, $d] = call('media_upload', ['file' => ['download_url' => signed($G1), 'file_id' => $fid, 'mime_type' => 'image/png', 'file_name' => 'generated-image.png'],
  'filename' => "Gateway Arch at Sunset $run", 'title' => 'Gateway Arch at sunset', 'alt' => 'The Gateway Arch glowing at sunset', 'caption' => 'St. Louis', 'description' => 'AI-generated illustration',
  'post_id' => $p1, 'set_featured' => true, 'insert' => ['position' => 'after_paragraph:1']]);
check('generated image from ChatGPT file param uploaded', !$e && !empty($d['id']), $d);
check('converted to WebP', ($d['mime'] ?? '') === 'image/webp' && preg_match('/\.webp$/', $d['url'] ?? ''), $d);
check('SEO file name from "filename"', strpos($d['url'] ?? '', "gateway-arch-at-sunset-$run") !== false, $d['url'] ?? '');
check('title, alt, caption, description set', ($d['title'] ?? '') === 'Gateway Arch at sunset' && $d['alt'] === 'The Gateway Arch glowing at sunset' && $d['caption'] === 'St. Louis' && $d['description'] === 'AI-generated illustration', $d);
check('attached to post', ($d['attached_to'] ?? null) === $p1, $d);
$p = post($p1);
check('featured image set', ($p['featured_image']['id'] ?? 0) === $d['id'], $p['featured_image'] ?? null);
check('inserted after first paragraph as image block', preg_match('/First paragraph\.<\/p>\s*<!-- wp:image \{"id":' . $d['id'] . '/', $p['content']) || preg_match('/First paragraph\.<\/p>\s*<figure[^>]*><img[^>]*wp-image-' . $d['id'] . '/', $p['content']), $p['content']);
$first = $d['id'];
[$e, $d] = call('media_upload', ['file' => ['download_url' => signed($G1), 'file_id' => $fid]]);
check('same ChatGPT file again (new link) → reused, no duplicate', !$e && $d['id'] === $first && $d['reused_existing'] === true, $d);
[$e, $d] = call('media_upload', ['file' => ['download_url' => signed($G2, -10), 'file_id' => "file_exp_$run"]]);
check('expired ChatGPT link → clear error', $e && ($d['code'] ?? '') === 'chatgpt_link_expired' && !empty($d['hint']), $d);
[$e, $d] = call('media_upload', ['url' => '/mnt/data/generated-image.png']);
check('/mnt/data path → explains it is not reachable + what to do', $e && $d['code'] === 'local_path_not_accessible' && strpos($d['hint'], 'media_upload_link') !== false, $d);
[$e, $d] = call('media_upload', ['file' => ['download_url' => '/mnt/data/x.png', 'file_id' => 'file_x']]);
check('file param holding a local path → same clear error', $e && $d['code'] === 'local_path_not_accessible', $d);
[$e, $d] = call('media_upload', ['url' => signed($G2), 'base64' => 'AAAA']);
check('two sources → refused', $e && $d['code'] === 'multiple_sources', $d);

echo "Upload links (PUT / multipart)\n";
$bytes = file_get_contents("$img/$G2");
[$e, $l] = call('media_upload_link', ['filename' => 'hero.png', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]);
check('link created', !$e && !empty($l['upload_url']) && preg_match('/^up_/', $l['upload_id']) && strpos($l['curl'], 'PUT') !== false, $l);
[$code, $r] = http('PUT', $l['upload_url'], $bytes, ['Content-Type: image/png']);
$rj = json_decode($r, true);
check('PUT upload accepted', $code === 200 && $rj['ok'] && $rj['bytes'] === strlen($bytes), [$code, $r]);
[$code, $r] = http('PUT', $l['upload_url'], $bytes, ['Content-Type: image/png']);
check('link is single-use', $code === 409, [$code, $r]);
[$e, $d] = call('media_upload', ['upload_id' => $l['upload_id'], 'alt' => 'Green lines', 'filename' => "green-lines-$run"]);
check('import by upload_id', !$e && $d['mime'] === 'image/webp' && $d['alt'] === 'Green lines', $d);
$up1 = $d['id'];
[$e, $d] = call('media_upload', ['upload_id' => $l['upload_id']]);
check('same upload_id again → same media item', !$e && $d['id'] === $up1, $d);
[$e, $l2] = call('media_upload_link', ['filename' => 'photo3.jpg']);
[$code, $r] = http('POST', $l2['upload_url'], null, [], ['file' => new CURLFile("$img/$P3", 'image/jpeg', 'photo3.jpg')]);
check('multipart POST upload accepted', $code === 200 && json_decode($r, true)['ok'], [$code, $r]);
[$e, $d] = call('media_upload', ['upload_id' => $l2['upload_id']]); check('multipart import', !$e && !empty($d['id']), $d);
[$e, $l3] = call('media_upload_link', ['size' => 999]);
[$e, $lc] = call('media_upload_link', []);
$mh = curl_multi_init(); $hs = [];
foreach ([1, 2, 3] as $n) { $h = curl_init($lc['upload_url']); curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $bytes, CURLOPT_RETURNTRANSFER => 1]); curl_multi_add_handle($mh, $h); $hs[] = $h; }
do { curl_multi_exec($mh, $act); curl_multi_select($mh); } while ($act);
$codes = array_map(function ($h) { return curl_getinfo($h, CURLINFO_HTTP_CODE); }, $hs); sort($codes);
check('3 simultaneous uploads to one link: exactly one accepted', $codes === [200, 409, 409], $codes);
[$code, $r] = http('PUT', $l3['upload_url'], $bytes); check('size mismatch rejected', $code === 400 && json_decode($r, true)['code'] === 'size_mismatch', [$code, $r]);
[$e, $l4] = call('media_upload_link', ['sha256' => str_repeat('a', 64)]);
[$code, $r] = http('PUT', $l4['upload_url'], $bytes); check('checksum mismatch rejected', $code === 400 && json_decode($r, true)['code'] === 'checksum_mismatch', [$code, $r]);
[$e, $l5] = call('media_upload_link', []);
wp_eval('global $wpdb; $wpdb->update($wpdb->prefix."scmcp_uploads", ["expires" => time() - 5], ["upload_id" => "' . $l5['upload_id'] . '"]);');
[$code, $r] = http('PUT', $l5['upload_url'], $bytes); check('expired link rejected (410)', $code === 410, [$code, $r]);
[$code, $r] = http('PUT', "$site/index.php?rest_route=/sitechat/v1/upload/" . str_repeat('A', 48), $bytes); check('made-up link rejected (404)', $code === 404, [$code, $r]);
[$e, $d] = call('media_upload', ['upload_id' => $l5['upload_id']]); check('import of never-uploaded link → explains', $e && in_array($d['code'], ['upload_pending', 'upload_expired'], true), $d);
[$e, $l6] = call('media_upload_link', []);
http('PUT', $l6['upload_url'], '<html><body>not an image</body></html>');
[$e, $d] = call('media_upload', ['upload_id' => $l6['upload_id']]); check('HTML uploaded as "image" → refused by content', $e && $d['code'] === 'unsupported_type', $d);
[$e, $l7] = call('media_upload_link', []);
http('PUT', $l7['upload_url'], file_get_contents("$img/evil.svg"));
[$e, $d] = call('media_upload', ['upload_id' => $l7['upload_id']]); check('SVG (can hold scripts) refused', $e && $d['code'] === 'unsupported_type', $d);
[$e, $l8] = call('media_upload_link', []);
wp_eval('global $wpdb; $wpdb->update($wpdb->prefix."scmcp_uploads", ["user_id" => 999], ["upload_id" => "' . $l8['upload_id'] . '"]);');
http('PUT', $l8['upload_url'], $bytes);
[$e, $d] = call('media_upload', ['upload_id' => $l8['upload_id']]); check("another user's upload cannot be imported", $e && $d['code'] === 'forbidden', $d);
wp_eval('$s = get_option("scmcp_settings"); $s["media_max_mb"] = 1; update_option("scmcp_settings", $s);');
[$e, $l9] = call('media_upload_link', []);
[$code, $r] = http('PUT', $l9['upload_url'], str_repeat('x', 1100000)); check('over size limit rejected while streaming (413)', $code === 413, [$code, $r]);
[$e, $d] = call('media_upload_link', ['size' => 5 * 1048576]); check('too-large announced size refused up front', $e && $d['code'] === 'file_too_large', $d);
wp_eval('$s = get_option("scmcp_settings"); $s["media_max_mb"] = 20; update_option("scmcp_settings", $s);');

echo "Base64\n";
$small = file_get_contents("$img/$P3");
[$e, $d] = call('media_upload', ['base64' => base64_encode($small), 'filename' => "b64-$run.jpg", 'sha256' => hash('sha256', $small), 'alt' => 'Orange']);
check('base64 with matching sha256', !$e && !empty($d['id']), $d);
[$e, $d2] = call('media_upload', ['base64' => base64_encode($small), 'filename' => 'again.jpg', 'alt' => 'Different alt']);
check('same bytes again → reused (hash)', !$e && $d2['id'] === $d['id'] && $d2['reused_existing'], $d2);
check('reusing does not overwrite existing alt text', $d2['alt'] === 'Orange', $d2['alt'] ?? null);
[$e, $d3] = call('media_upload', ['media_id' => $d['id'], 'alt' => 'Edited on purpose']);
check('explicit media_id edits metadata', !$e && $d3['alt'] === 'Edited on purpose', $d3);
$bad = base64_encode($small); $bad[200] = $bad[200] === 'A' ? 'B' : 'A';
[$e, $d] = call('media_upload', ['base64' => $bad, 'filename' => 'bad.jpg', 'sha256' => hash('sha256', $small)]);
check('corrupted base64 caught by sha256, nothing saved', $e && $d['code'] === 'checksum_mismatch', $d);
[$e, $d] = call('media_upload', ['base64' => substr(base64_encode(file_get_contents("$img/$G2")), 0, 400), 'filename' => 'cut.png']);
check('truncated image → clear error', $e && in_array($d['code'], ['corrupt_image', 'bad_base64'], true), $d);

echo "Optimisation\n";
[$e, $d] = call('media_upload', ['url' => "$site/test-images/$BIG", 'alt' => 'Big']);
check('4000×3000 PNG resized to 2560 and WebP', !$e && $d['mime'] === 'image/webp' && max($d['width'], $d['height']) === 2560, $d);
check('smaller than the original', !$e && $d['filesize'] < filesize("$img/$BIG"), [$d['filesize'] ?? null, filesize("$img/$BIG")]);
[$e, $d] = call('media_upload', ['url' => "$site/test-images/logo.png?keep=$run", 'optimize' => false]);
check('optimize=false keeps PNG', !$e && $d['mime'] === 'image/png', $d);

echo "publish_article\n";
$content = "<h2>Why visit</h2>\n<p>The Arch is iconic.</p>\n[[image:arch]]\n<h2>Food</h2>\n<p>Toasted ravioli.</p>\n[[image:food]]\n<p>Closing words.</p>\n<img src=\"$site/test-images/photo3.jpg?ext=$run\" alt=\"Outside image\">";
[$e, $d] = call('publish_article', ['title' => "Weekend in St. Louis $run", 'content' => $content, 'status' => 'publish', 'categories' => ['Travel'], 'tags' => ['St. Louis'],
  'excerpt' => 'Two days in STL', 'seo' => ['title' => 'Weekend in St. Louis', 'description' => 'Plan a perfect weekend in St. Louis.'],
  'image_files' => [['download_url' => signed($G1), 'file_id' => "file_pa1_$run"], ['download_url' => signed($G2), 'file_id' => "file_pa2_$run"], ['download_url' => signed($P3), 'file_id' => "file_pa3_$run"]],
  'images' => [['file_index' => 0, 'featured' => true, 'alt' => 'Hero', 'filename' => "stl-hero-$run"], ['file_index' => 1, 'key' => 'arch', 'alt' => 'Arch close-up', 'caption' => 'The Arch'], ['file_index' => 2, 'key' => 'food', 'alt' => 'Toasted ravioli']]]);
check('article published', !$e && $d['status'] === 'publish' && $d['published'], $d);
$pid = $d['post']['id'] ?? 0;
check('3 images imported, hero is featured and not in text', count($d['images'] ?? []) === 3 && $d['images'][0]['featured'] && $d['images'][0]['placed'] === 'not in content', $d['images'] ?? $d);
$p = post($pid);
check('placeholders replaced by image blocks/figures', strpos($p['content'], '[[image:') === false && substr_count($p['content'], 'wp-image-') >= 3, $p['content']);
check('arch image right after "The Arch is iconic."', preg_match('/The Arch is iconic\.<\/p>\s*(<!-- wp:image|<figure)/', $p['content']), $p['content']);
check('caption rendered', strpos($p['content'], '<figcaption class="wp-element-caption">The Arch</figcaption>') !== false, $p['content']);
check('outside <img> in content imported too', count($d['content_images_imported']) === 1 && strpos($p['content'], '?ext=') === false, $d['content_images_imported']);
check('featured image is the hero', $p['featured_image']['id'] === $d['images'][0]['media_id'], $p['featured_image']);
check('categories/tags set', in_array('Travel', array_column($p['categories'] ?? [], 'name') ?: (array)($p['categories'] ?? [])) || strpos(json_encode($p), 'Travel') !== false, $p['categories'] ?? null);
$ids = implode(',', array_map('intval', array_column($d['images'], 'media_id')));
$parents = json_decode(wp_eval('$o = []; foreach ([' . $ids . '] as $m) $o[] = (int)get_post_field("post_parent", $m); echo json_encode($o);'), true);
$okAttach = true; foreach ($d['images'] as $i => $x) if (!$x['reused_existing'] && $parents[$i] !== $pid) $okAttach = false;
check('every newly imported image is attached to the article (reused ones keep their first post)', $okAttach, [$d['images'], $parents]);
[$e, $d] = call('publish_article', ['title' => "Broken image $run", 'content' => "<p>Hi</p>\n[[image:1]]", 'status' => 'publish', 'image_files' => [['download_url' => signed($G2, -5), 'file_id' => "file_bad_$run"]]]);
check('failed image → kept as draft with explanation', !$e && $d['status'] === 'draft' && ($d['images_failed'][0]['code'] ?? '') === 'chatgpt_link_expired' && strpos(implode(' ', $d['warnings']), 'draft') !== false, $d);
check('…and the unused placeholder was removed', strpos(post($d['post']['id'])['content'], '[[image') === false);
[$e, $d] = call('publish_article', ['title' => "Skip image $run", 'content' => '<p>Hi</p>', 'status' => 'publish', 'on_image_error' => 'skip', 'images' => [['url' => "$site/test-images/missing-$run.jpg"]]]);
check('on_image_error=skip publishes anyway', !$e && $d['status'] === 'publish' && count($d['images_failed']) === 1, $d);
[$e, $d] = call('publish_article', ['id' => $pid, 'title' => "Weekend in St. Louis $run", 'content' => $p['content'] . "\n<p>Update.</p>", 'status' => 'publish', 'images' => [['upload_id' => $l['upload_id'], 'placement' => 'end', 'alt' => 'Lines']]]);
check('update existing article: stays published, image appended', !$e && $d['status'] === 'publish' && $d['images'][0]['media_id'] === $up1 && $d['images'][0]['placed'] === 'end', $d);
[$e, $d] = call('publish_article', ['title' => "Plain text $run", 'content' => "Intro line.\n\n[[image:1]]\n\nEnd line.", 'status' => 'draft', 'images' => [['url' => "$site/test-images/hero.jpg?pt=$run", 'alt' => 'Hero']]]);
check('plain-text content with placeholder works', !$e && strpos(post($d['post']['id'])['content'], 'wp-image-') !== false && strpos(post($d['post']['id'])['content'], '[[image') === false, post($d['post']['id'])['content'] ?? $d);

echo "Custom GPT Actions (openaiFileIdRefs)\n";
$ref = ['name' => 'generated.png', 'id' => "file-gpt-$run", 'mime_type' => 'image/png', 'download_link' => signed($G2)];
$pg = $newPost("GPT $run");
[$code, $r] = http('POST', "$site/index.php?rest_route=/sitechat/v1/actions/upload", json_encode(['openaiFileIdRefs' => [$ref], 'alt' => 'From GPT', 'post_id' => $pg, 'set_featured' => true, 'insert_position' => 'end']), ["Authorization: Bearer $key", 'Content-Type: application/json']);
$rj = json_decode($r, true);
check('uploadImages with openaiFileIdRefs', $code === 200 && $rj['ok'] && $rj['results'][0]['mime'] === 'image/webp' && $rj['results'][0]['featured_of'] === $pg && $rj['results'][0]['inserted_into'] === $pg, $r);
[$code, $r] = http('POST', "$site/index.php?rest_route=/sitechat/v1/actions/call", json_encode(['tool' => 'publish_article', 'arguments' => ['title' => "GPT article $run", 'content' => "<p>Hello</p>\n[[image:1]]", 'status' => 'publish', 'images' => [['file_index' => 0, 'alt' => 'GPT image']]],
  'openaiFileIdRefs' => [['name' => 'g.png', 'id' => "file-gpt2-$run", 'mime_type' => 'image/png', 'download_link' => signed($G1)]]]), ["Authorization: Bearer $key", 'Content-Type: application/json']);
$rj = json_decode($r, true);
check('runTool publish_article with openaiFileIdRefs', $code === 200 && $rj['ok'] && $rj['result']['published'] && count($rj['result']['images']) === 1, $r);
[$code, $r] = http('POST', "$site/index.php?rest_route=/sitechat/v1/actions/upload", json_encode(['openaiFileIdRefs' => ['/mnt/data/image.png']]), ["Authorization: Bearer $key", 'Content-Type: application/json']);
check('bare /mnt/data path in openaiFileIdRefs → clear error', strpos($r, 'local_path_not_accessible') !== false, $r);
$spec = json_decode(http('GET', "$site/index.php?rest_route=/sitechat/v1/openapi.json")[1], true);
check('OpenAPI has uploadImages + openaiFileIdRefs', isset($spec['paths']['/actions/upload']['post']['requestBody']['content']['application/json']['schema']['properties']['openaiFileIdRefs']), array_keys($spec['paths'] ?? []));

echo "Permissions & robustness\n";
$ro = trim(wp_eval('wp_set_current_user(1); echo scmcp_create_key("RO ' . $run . '", 1, ["level" => "readonly"]);'));
[$e, $d] = call('media_upload', ['url' => signed($G2)], $ro);
check('read-only connection cannot upload', $e && strpos(json_encode($d), 'read-only') !== false, $d);
[$e, $d] = call('media_upload_link', [], $ro); check('read-only connection cannot create upload links', $e, $d);
[$e, $d, $code] = call('test_fatal', []);
check('PHP fatal (out of memory) → readable tool error, HTTP 200, not "internal error"', $code === 200 && $e && ($d['code'] ?? '') === 'server_fatal' && stripos($d['error'], 'memory') !== false, [$code, $d]);
[$code, $d] = rpc('ping'); check('server fine after the fatal', $code === 200);
$log = wp_eval('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}scmcp_log WHERE tool=\'(file upload)\'");');
check('uploads to links appear in the activity log', (int)$log >= 3, $log);
$st = wp_eval('global $wpdb; foreach (["' . $l6['upload_id'] . '", "' . $l7['upload_id'] . '", "' . $l['upload_id'] . '"] as $u) { $r = $wpdb->get_row($wpdb->prepare("SELECT status, path FROM {$wpdb->prefix}scmcp_uploads WHERE upload_id=%s", $u)); echo $r->status, ":", $r->path === "" ? "nofile" : (file_exists($r->path) ? "file" : "gone"), " "; }');
check('temp files deleted after import and after refusal', trim($st) === 'rejected:nofile rejected:nofile used:nofile', $st);
[$e, $d] = call('media_upload', ['upload_id' => $l6['upload_id']]); check('refused upload cannot be retried', $e && $d['code'] === 'upload_rejected', $d);

echo "\nRESULT: $pass passed, $fail failed\n";
