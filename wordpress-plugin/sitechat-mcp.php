<?php
/**
 * Plugin Name:       SiteChat MCP — Manage WordPress from ChatGPT & Claude
 * Description:       Turns your WordPress site into a secure MCP server. Connect ChatGPT or Claude and manage posts, pages, page builders (Elementor, WPBakery, Divi, Beaver Builder, Bricks, Oxygen, Avada), media, plugins, themes, SEO (Yoast, Rank Math, AIOSEO, SEOPress), cache (WP Rocket, LiteSpeed, W3 Total Cache and more), Jetpack, WooCommerce, users, settings and anything with a REST API, just by chatting.
 * Version:           1.2.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Plugin URI:        https://odealing.com/
 * Author:            ODealing
 * Author URI:        https://odealing.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       sitechat-mcp
 */

if (!defined('ABSPATH')) exit;

define('SCMCP_VERSION', '1.2.1');
define('SCMCP_FILE', __FILE__);
define('SCMCP_DIR', plugin_dir_path(__FILE__));
define('SCMCP_URL', plugin_dir_url(__FILE__));
define('SCMCP_NS', 'sitechat/v1');
define('SCMCP_PROTOCOL', '2025-06-18');

require_once SCMCP_DIR . 'includes/helpers.php';
require_once SCMCP_DIR . 'includes/registry.php';
require_once SCMCP_DIR . 'includes/auth.php';
require_once SCMCP_DIR . 'includes/oauth.php';
require_once SCMCP_DIR . 'includes/server.php';
require_once SCMCP_DIR . 'includes/apikeys.php';
require_once SCMCP_DIR . 'includes/sessions.php';
require_once SCMCP_DIR . 'includes/features.php';
require_once SCMCP_DIR . 'includes/builders-core.php';
require_once SCMCP_DIR . 'includes/media-import.php';
foreach (glob(SCMCP_DIR . 'includes/tools/*.php') as $f) require_once $f;
if (is_admin()) require_once SCMCP_DIR . 'admin/settings.php';

register_activation_hook(__FILE__, 'scmcp_activate');
function scmcp_activate() {
  global $wpdb;
  require_once ABSPATH . 'wp-admin/includes/upgrade.php';
  $c = $wpdb->get_charset_collate();
  dbDelta("CREATE TABLE {$wpdb->prefix}scmcp_clients (
    client_id varchar(64) NOT NULL,
    client_secret_hash varchar(64) DEFAULT '' NOT NULL,
    name varchar(190) DEFAULT '' NOT NULL,
    redirect_uris text NOT NULL,
    meta longtext NULL,
    created datetime NOT NULL,
    PRIMARY KEY  (client_id)
  ) $c;");
  dbDelta("CREATE TABLE {$wpdb->prefix}scmcp_tokens (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    token_hash char(64) NOT NULL,
    type varchar(10) NOT NULL,
    client_id varchar(64) NOT NULL,
    user_id bigint(20) unsigned NOT NULL,
    expires bigint(20) unsigned NOT NULL,
    created datetime NOT NULL,
    last_used datetime NULL,
    revoked tinyint(1) DEFAULT 0 NOT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY token_hash (token_hash),
    KEY client_user (client_id,user_id)
  ) $c;");
  dbDelta("CREATE TABLE {$wpdb->prefix}scmcp_log (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    ts datetime NOT NULL,
    user_id bigint(20) unsigned DEFAULT 0 NOT NULL,
    client varchar(190) DEFAULT '' NOT NULL,
    client_id varchar(64) DEFAULT '' NOT NULL,
    session varchar(64) DEFAULT '' NOT NULL,
    kind varchar(10) DEFAULT '' NOT NULL,
    status varchar(20) DEFAULT 'ok' NOT NULL,
    tool varchar(100) NOT NULL,
    args longtext NULL,
    ok tinyint(1) DEFAULT 1 NOT NULL,
    message text NULL,
    ip varchar(64) DEFAULT '' NOT NULL,
    ms int(10) unsigned DEFAULT 0 NOT NULL,
    PRIMARY KEY  (id),
    KEY ts (ts),
    KEY client_id (client_id)
  ) $c;");
  $s = get_option('scmcp_settings');
  if (!is_array($s)) update_option('scmcp_settings', scmcp_default_settings(), false);
  if (!wp_next_scheduled('scmcp_daily')) wp_schedule_event(time() + 3600, 'daily', 'scmcp_daily');
  update_option('scmcp_db_version', SCMCP_VERSION, false);
}

register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook('scmcp_daily'); });

// Run the installer again after an update that changed tables
add_action('plugins_loaded', function () {
  if (get_option('scmcp_db_version') !== SCMCP_VERSION) scmcp_activate();
});

function scmcp_default_settings() {
  return [
    'enabled'         => true,
    'read_only'       => false,   // when on, only read tools work
    // Safety switches for powerful actions (all can be changed in Settings → SiteChat MCP)
    'allow_delete'    => true,    // trash/delete posts, media, terms, comments
    'allow_extensions'=> true,    // install / update / delete plugins & themes
    'allow_core'      => false,   // update WordPress core
    'allow_users'     => true,    // create / edit / delete users
    'allow_options'   => true,    // change raw options (settings of any plugin)
    'allow_rest'      => true,    // call any REST API route (WooCommerce, Yoast, Jetpack, Elementor…)
    'allow_sql_read'  => true,    // read-only database queries
    'allow_sql_write' => false,   // INSERT/UPDATE/DELETE queries
    'allow_files'     => false,   // read & edit files (themes, plugins, .htaccess)
    'require_confirm' => true,    // destructive tools need confirm:true (the AI must ask you first)
    'approve_cap'     => 'manage_options',
    'secret_enabled'  => false,
    'secret_key'      => '',
    'secret_user'     => 0,
    'log_days'        => 90,
    'disabled_tools'  => [],
    'disabled_modules'=> [],      // whole feature groups switched off (Controls tab)
    'rate_limit'      => 120,     // max actions per minute per connection (0 = no limit)
    'notify_email'    => get_option('admin_email'),
    'notify_destructive' => false, // email when the AI deletes/updates/changes settings
    'notify_new_app'  => true,     // email when a new app is approved
    'notify_failed_auth' => false, // email on rejected keys/tokens (max 1/hour per IP)
  ];
}

add_action('scmcp_daily', function () {
  global $wpdb;
  $days = max(1, (int)scmcp_setting('log_days', 90));
  $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}scmcp_log WHERE ts < %s", gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));
  $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}scmcp_tokens WHERE expires < %d", time() - DAY_IN_SECONDS));
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($l) {
  array_unshift($l, '<a href="' . esc_url(admin_url('options-general.php?page=sitechat-mcp')) . '">' . esc_html__('Connect & settings', 'sitechat-mcp') . '</a>');
  return $l;
});
