#!/usr/bin/env bash
# Builds a real subdirectory multisite (SQLite) on http://localhost (port 80; WordPress refuses networks on other ports).
# Run after run.sh (needs /tmp/lic-site1 and the mock server). Then: php multisite-test.php /tmp/lic-ms
set -e
HERE="$(cd "$(dirname "$0")" && pwd)"; D=/tmp/lic-ms
pkill -f "php -S localhost:80 " 2>/dev/null || true
rm -rf $D; mkdir -p $D; cp -r /tmp/lic-site1/wp $D/wp; rm -rf $D/wp/wp-content/database; cd $D
cp "$HERE/fixtures/multisite-router.php" router.php
sed -i "s#define('WP_HOME','http://localhost:8080'); define('WP_SITEURL','http://localhost:8080');##" wp/wp-config.php
sed -i "s#if (!defined('ABSPATH'))#define('WP_ALLOW_MULTISITE', true);\nif (file_exists(__DIR__ . '/ms-on.php')) require __DIR__ . '/ms-on.php';\nif (!defined('ABSPATH'))#" wp/wp-config.php
php -r '$_SERVER["HTTP_HOST"]="localhost"; define("WP_INSTALLING", true); require "wp/wp-load.php"; require_once ABSPATH."wp-admin/includes/upgrade.php"; wp_install("MS Test","admin","admin@example.com",true,"",wp_generate_password(20)); update_option("home","http://localhost"); update_option("siteurl","http://localhost");'
php -r '$_SERVER["HTTP_HOST"]="localhost"; define("WP_INSTALLING_NETWORK", true); require "wp/wp-load.php"; require_once ABSPATH."wp-admin/includes/upgrade.php"; require_once ABSPATH."wp-admin/includes/network.php"; foreach ($wpdb->tables("ms_global") as $t => $pt) $wpdb->$t = $pt; install_network(); populate_network(1, "localhost", "admin@example.com", "MS Test", "/", false);'
printf "<?php\ndefine('MULTISITE', true); define('SUBDOMAIN_INSTALL', false); define('DOMAIN_CURRENT_SITE', 'localhost'); define('PATH_CURRENT_SITE', '/'); define('SITE_ID_CURRENT_SITE', 1); define('BLOG_ID_CURRENT_SITE', 1);\n" > wp/ms-on.php
php -r '$_SERVER["HTTP_HOST"]="localhost"; require "wp/wp-load.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; wp_set_current_user(1); grant_super_admin(1); wpmu_create_blog("localhost", "/site2/", "Site 2", 1); activate_plugin("sitechat-mcp/sitechat-mcp.php", "", true);'
(PHP_CLI_SERVER_WORKERS=4 nohup php -S localhost:80 router.php > server.log 2>&1 &)
sleep 1; echo "Multisite at http://localhost/ and http://localhost/site2/"
