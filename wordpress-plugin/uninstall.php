<?php
// Removes SiteChat MCP data when the plugin is deleted from the Plugins screen.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
global $wpdb;
foreach (['scmcp_clients', 'scmcp_tokens', 'scmcp_log'] as $t) $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}$t");
foreach (['scmcp_settings', 'scmcp_db_version', 'scmcp_maintenance', 'scmcp_redirects'] as $o) delete_option($o);
wp_clear_scheduled_hook('scmcp_daily');
delete_post_meta_by_key('_scmcp_builder_backups');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'scmcp\_styles\_undo\_%'");
