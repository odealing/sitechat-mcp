<?php
// Media tests against a REAL WordPress (see setup.sh). Usage: php media-test.php <site-url> <key>
[$_, $site, $key] = $argv + [null, 'http://localhost:8080', trim(@file_get_contents(__DIR__ . '/key.txt'))];
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . (is_string($i) ? substr($i, 0, 400) : json_encode($i)) . "\n"; } }
function call($tool, $args = []) {
  global $site, $key;
  $ch = curl_init("$site/index.php?rest_route=/sitechat/v1/mcp");
  curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 180, CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new stdClass()]])]);
  $r = json_decode(curl_exec($ch), true)['result'] ?? null;
  $d = json_decode($r['content'][0]['text'] ?? 'null', true);
  return [!empty($r['isError']), $d ?? ($r['content'][0]['text'] ?? '')];
}
$img = "$site/test-images"; $run = mt_rand();

echo "Uploading\n";
[$e, $d] = call('media_upload', ['url' => "$img/hero.jpg?v=" . mt_rand(), 'alt' => 'Hero']);
check('upload by URL (JPEG kept or converted to WebP)', !$e && in_array($d['mime'], ['image/jpeg', 'image/webp'], true) && $d['alt'] === 'Hero', $d);
$first = $d['id'] ?? 0;
[$e, $d] = call('media_upload', ['url' => "$img/hero.jpg?v=same$run"]); [$e2, $d2] = call('media_upload', ['url' => "$img/hero.jpg?v=same$run"]);
check('same URL twice reuses the media item (no duplicates)', !$e && !$e2 && $d['id'] === $d2['id'], [$d['id'] ?? null, $d2['id'] ?? null]);
[$e, $d] = call('media_upload', ['url' => "$site/"]);
check('web page instead of image → clear error', $e && stripos($d['error'] ?? '', 'web page') !== false, $d);
[$e, $d] = call('media_upload', ['url' => "$img/does-not-exist.jpg"]);
check('missing image → clear 404 error', $e && strpos($d['error'] ?? '', '404') !== false, $d);
[$e, $d] = call('media_upload', ['url' => "$img/hero.jpg", 'post_id' => 999999, 'set_featured' => true]);
check('featured on missing post → error, not silent', $e, $d);

echo "Images inside post content\n";
[$e, $d] = call('post_create', ['title' => 'Inline images', 'status' => 'publish', 'content' => "<p>Intro</p><img src=\"$img/hero.jpg?inline=1&r=$run\" alt=\"Our team\"><p>More</p><!-- wp:image --><figure class=\"wp-block-image\"><img src=\"$img/logo.png?inline=2&r=$run\" alt=\"Logo\"/></figure><!-- /wp:image -->"]);
$pid = $d['created']['id'] ?? 0;
check('post created', !$e && $pid, $d);
check('report lists imported images', count($d['images_imported'] ?? []) === 2, $d);
[$e, $p] = call('post_get', ['id' => $pid]);
$c = $p['content'] ?? '';
check('content now uses the media library URLs', strpos($c, '/wp-content/uploads/') !== false && strpos($c, 'test-images') === false, $c);
check('images carry wp-image-ID class', preg_match_all('/wp-image-\d+/', $c) === 2, $c);
check('block image gets its media id', preg_match('/<!-- wp:image \{"id":\d+/', $c), $c);
check('alt text kept on the media item', !empty($p['featured_image']['alt']), $p['featured_image'] ?? null);
check('first image became the featured image', !empty($p['featured_image']) && strpos($p['featured_image']['url'], '/wp-content/uploads/') !== false, $p['featured_image'] ?? null);
[$e, $m] = call('media_list', ['per_page' => 100]);
$attached = array_filter($m['items'] ?? $m, function ($x) use ($pid) { return ($x['attached_to'] ?? null) === $pid; });
check('images attached to the post in the media library', count($attached) === 2, $m);
[$e, $d] = call('post_create', ['title' => 'Keep external', 'content' => "<img src=\"$img/hero.jpg?x=3&r=$run\">", 'import_images' => false]);
[$e, $p] = call('post_get', ['id' => $d['created']['id']]); check('import_images=false leaves URLs alone', strpos($p['content'], 'test-images') !== false);

echo "Fix existing posts\n";
[$e, $d] = call('post_update', ['id' => $d['created']['id'], 'content' => "<p>x</p><img src=\"$img/hero.jpg?x=4&r=$run\">"]);
[$e, $p] = call('post_get', ['id' => $d['updated']['id'] ?? $d['id'] ?? 0]); check('post_update imports too', strpos($p['content'] ?? '', '/wp-content/uploads/') !== false, $p['content'] ?? $d);
$old = call('post_create', ['title' => 'Old hotlinked', 'content' => "<img src=\"$img/hero.jpg?x=5&r=$run\">", 'import_images' => false])[1]['created']['id'];
[$e, $d] = call('post_import_images', ['id' => $old]);
[$e2, $p] = call('post_get', ['id' => $old]);
check('post_import_images fixes an existing post', !$e && count($d['imported'] ?? []) === 1 && strpos($p['content'], '/wp-content/uploads/') !== false, $d);

echo "Page builder sections\n";
$bp = call('post_create', ['title' => 'Builder images', 'type' => 'page'])[1]['created']['id'];
[$e, $d] = call('builder_add_section', ['id' => $bp, 'widgets' => [['type' => 'image', 'url' => "$img/logo.png?bb=$run", 'alt' => 'Logo']]]);
[$e2, $p] = call('post_get', ['id' => $bp]);
check('builder image imported, attached and linked by id', !$e && preg_match('/<!-- wp:image \{"id":\d+/', $p['content'] ?? '') && strpos($p['content'], '/wp-content/uploads/') !== false, [$d, $p['content'] ?? null]);

echo "\nRESULT: $pass passed, $fail failed\n";
