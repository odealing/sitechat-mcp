<?php
// Removes SiteChat MCP data when the plugin is deleted from the Plugins screen.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
global $wpdb;
foreach (['scmcp_clients', 'scmcp_tokens', 'scmcp_log'] as $t) $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}$t");
foreach (['scmcp_settings', 'scmcp_db_version', 'scmcp_maintenance', 'scmcp_redirects'] as $o) delete_option($o);
wp_clear_scheduled_hook('scmcp_daily');
delete_post_meta_by_key('_scmcp_builder_backups');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'scmcp\_styles\_undo\_%'");

$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}scmcp_uploads");
$up = wp_upload_dir(null, false); if (is_dir($up['basedir'] . '/sitechat-tmp')) { foreach (glob($up['basedir'] . '/sitechat-tmp/{,.}*', GLOB_BRACE) as $f) if (is_file($f)) @unlink($f); @rmdir($up['basedir'] . '/sitechat-tmp'); }

foreach (['scmcp_license', 'scmcp_license_instance', 'scmcp_license_transport'] as $o) delete_option($o);
delete_site_transient('scmcp_update_info');
wp_clear_scheduled_hook('scmcp_license_cron'); wp_clear_scheduled_hook('scmcp_license_retry');
