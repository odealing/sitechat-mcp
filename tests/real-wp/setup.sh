#!/usr/bin/env bash
# Real-WordPress test site (SQLite, no MySQL needed). Needs PHP 8 with pdo_sqlite + gd, git, curl.
# Usage: tests/real-wp/setup.sh [dir]   then: php tests/real-wp/media-test.php http://localhost:8080 "$(cat <dir>/key.txt)"
set -e
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
DIR="${1:-/tmp/sitechat-realwp}"; mkdir -p "$DIR"; cd "$DIR"
[ -d wp ] || git clone -q --depth 1 https://github.com/WordPress/WordPress.git wp
[ -d sqlite ] || git clone -q --depth 1 https://github.com/WordPress/sqlite-database-integration.git sqlite
P=wp/wp-content/plugins/sqlite-database-integration
[ -d $P ] || cp -rL sqlite/packages/plugin-sqlite-database-integration $P
sed "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$DIR/$P#; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" $P/db.copy > wp/wp-content/db.php
cat > wp/wp-config.php <<'CFG'
<?php
define('DB_NAME','wp'); define('DB_USER',''); define('DB_PASSWORD',''); define('DB_HOST',''); define('DB_CHARSET','utf8'); define('DB_COLLATE','');
define('DB_DIR', __DIR__ . '/wp-content/database/'); define('DB_FILE','wp.sqlite');
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $k) define($k, 'test-only-' . $k);
$table_prefix = 'wp_';
define('WP_DEBUG', true); define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false);
define('WP_HOME','http://localhost:8080'); define('WP_SITEURL','http://localhost:8080'); define('FS_METHOD','direct');
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
CFG
ln -sfn "$REPO/wordpress-plugin" wp/wp-content/plugins/sitechat-mcp
mkdir -p wp/test-images
php -r '$i=imagecreatetruecolor(1200,800);imagefill($i,0,0,imagecolorallocate($i,120,60,230));imagejpeg($i,"wp/test-images/hero.jpg",85);imagepng($i,"wp/test-images/logo.png");imagejpeg($i,"wp/test-images/noext");'
cat > boot.php <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost:8080';
if (!file_exists(__DIR__ . '/wp/wp-content/database/wp.sqlite')) { define('WP_INSTALLING', true); }
require __DIR__ . '/wp/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (!is_blog_installed()) wp_install('SiteChat Test', 'admin', 'admin@example.com', true, '', wp_generate_password(20));
wp_set_current_user(1); activate_plugin('sitechat-mcp/sitechat-mcp.php');
file_put_contents(__DIR__ . '/key.txt', scmcp_create_key('Tests', 1));
PHP
php boot.php
(PHP_CLI_SERVER_WORKERS=6 php -S localhost:8080 -t wp > server.log 2>&1 &)
sleep 1; echo "Real WordPress at http://localhost:8080, key in $DIR/key.txt"
