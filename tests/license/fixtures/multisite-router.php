<?php
// php -S router for subdirectory multisite: /site2/wp-admin/... → /wp-admin/..., everything else → WordPress
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$p2 = preg_replace('#^/[a-z0-9-]+(/(wp-admin|wp-includes|wp-content)/.*|/wp-[a-z-]+\.php)$#', '$1', $p);
$f = __DIR__ . '/wp' . $p2;
if ($p2 !== $p && is_file($f)) { chdir(dirname($f)); $_SERVER['SCRIPT_NAME'] = $p2; $_SERVER['PHP_SELF'] = $p2; require $f; return true; }
if ($p !== '/' && is_file(__DIR__ . '/wp' . $p)) return false;
chdir(__DIR__ . '/wp'); require __DIR__ . '/wp/index.php';
