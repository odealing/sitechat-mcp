<?php
if (!defined('ABSPATH')) exit;

/** Accept "akismet", "akismet/akismet.php" or the plugin name; return the plugin file. */
function scmcp_find_plugin($q) {
  scmcp_admin_includes();
  $all = get_plugins(); $q = trim((string)$q);
  if (isset($all[$q])) return $q;
  foreach ($all as $file => $d) if (dirname($file) === $q || basename($file, '.php') === $q) return $file;
  foreach ($all as $file => $d) if (strcasecmp($d['Name'], $q) === 0) return $file;
  foreach ($all as $file => $d) if (stripos($d['Name'], $q) !== false) return $file;
  scmcp_fail("Plugin not found: $q. Use plugins_list to see installed plugins.");
}

function scmcp_fs_ready() {
  scmcp_admin_includes();
  if (!WP_Filesystem()) scmcp_fail('WordPress cannot write files directly on this server (it asks for FTP details). Add define(\'FS_METHOD\', \'direct\'); to wp-config.php, or install/update from the WordPress dashboard.');
}

function scmcp_upgrader_result($r, $skin, $what) {
  if (is_wp_error($r)) scmcp_fail($r->get_error_message());
  $errs = method_exists($skin, 'get_errors') ? $skin->get_errors() : null;
  if ($errs && $errs->has_errors()) scmcp_fail($errs->get_error_message());
  if ($r === false || $r === null) {
    $msgs = method_exists($skin, 'get_upgrade_messages') ? implode(' ', array_map('wp_strip_all_tags', (array)$skin->get_upgrade_messages())) : '';
    if ($r === false) scmcp_fail("Could not $what. " . $msgs);
  }
  return true;
}

function scmcp_plugin_info($file, $d = null) {
  $d = $d ?: get_plugins()[$file];
  $upd = get_site_transient('update_plugins');
  return ['file' => $file, 'slug' => dirname($file) === '.' ? basename($file, '.php') : dirname($file), 'name' => $d['Name'], 'version' => $d['Version'],
          'active' => is_plugin_active($file), 'network_active' => is_multisite() && is_plugin_active_for_network($file),
          'update_available' => isset($upd->response[$file]) ? $upd->response[$file]->new_version : null, 'author' => wp_strip_all_tags($d['Author']), 'description' => wp_trim_words(wp_strip_all_tags($d['Description']), 25),
          'auto_update' => in_array($file, (array)get_site_option('auto_update_plugins', []), true)];
}

function scmcp_detect_plugins() {
  $seo = []; $cache = [];
  $map_seo = ['wordpress-seo/wp-seo.php' => 'Yoast SEO', 'wordpress-seo-premium/wp-seo-premium.php' => 'Yoast SEO Premium', 'seo-by-rank-math/rank-math.php' => 'Rank Math', 'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' => 'All in One SEO Pro', 'wp-seopress/seopress.php' => 'SEOPress', 'autodescription/autodescription.php' => 'The SEO Framework', 'slim-seo/slim-seo.php' => 'Slim SEO'];
  $map_cache = ['wp-rocket/wp-rocket.php' => 'WP Rocket', 'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache', 'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache', 'wp-super-cache/wp-cache.php' => 'WP Super Cache', 'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache', 'autoptimize/autoptimize.php' => 'Autoptimize', 'sg-cachepress/sg-cachepress.php' => 'SiteGround Optimizer', 'breeze/breeze.php' => 'Breeze', 'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird', 'wp-optimize/wp-optimize.php' => 'WP-Optimize', 'nginx-helper/nginx-helper.php' => 'Nginx Helper', 'cache-enabler/cache-enabler.php' => 'Cache Enabler', 'cloudflare/cloudflare.php' => 'Cloudflare', 'perfmatters/perfmatters.php' => 'Perfmatters', 'flying-press/flying-press.php' => 'FlyingPress', 'swift-performance-lite/performance.php' => 'Swift Performance', 'comet-cache/comet-cache.php' => 'Comet Cache', 'powered-cache/powered-cache.php' => 'Powered Cache'];
  foreach ($map_seo as $f => $n) if (scmcp_plugin_active($f)) $seo[] = $n;
  foreach ($map_cache as $f => $n) if (scmcp_plugin_active($f)) $cache[] = $n;
  return [$seo, $cache];
}

add_action('scmcp_register_tools', function () {

  scmcp_tool(['name' => 'site_info', 'title' => 'Site overview', 'cap' => 'read',
    'desc' => 'Overview of the site: name, URLs, WordPress/PHP versions, active theme, active plugins, SEO and cache plugins detected, content counts, pending updates, and which SiteChat safety switches are on. Call this first.',
    'run' => function () {
      scmcp_admin_includes();
      global $wp_version;
      [$seo, $cache] = scmcp_detect_plugins();
      $theme = wp_get_theme(); $active = [];
      foreach ((array)get_option('active_plugins', []) as $f) { $d = get_plugins()[$f] ?? null; if ($d) $active[] = $d['Name'] . ' ' . $d['Version']; }
      $counts = []; foreach (['post', 'page'] as $t) { $c = wp_count_posts($t); $counts[$t] = ['published' => (int)$c->publish, 'drafts' => (int)$c->draft]; }
      if (post_type_exists('product')) { $c = wp_count_posts('product'); $counts['product'] = ['published' => (int)$c->publish]; }
      $s = scmcp_settings();
      return [
        'name' => get_bloginfo('name'), 'tagline' => get_bloginfo('description'), 'home_url' => home_url(), 'admin_url' => admin_url(),
        'wordpress' => $wp_version, 'php' => PHP_VERSION, 'multisite' => is_multisite(), 'language' => get_locale(), 'timezone' => wp_timezone_string(),
        'permalinks' => get_option('permalink_structure') ?: 'plain', 'search_engines_discouraged' => !get_option('blog_public'),
        'theme' => ['name' => $theme->get('Name'), 'version' => $theme->get('Version'), 'block_theme' => function_exists('wp_is_block_theme') && wp_is_block_theme(), 'child_of' => $theme->parent() ? $theme->parent()->get('Name') : null],
        'active_plugins' => $active, 'seo_plugins' => $seo, 'cache_plugins' => $cache,
        'woocommerce' => class_exists('WooCommerce'), 'jetpack' => class_exists('Jetpack'), 'elementor' => defined('ELEMENTOR_VERSION'), 'acf' => class_exists('ACF'),
        'content' => $counts, 'users' => (int)count_users()['total_users'], 'comments_pending' => (int)wp_count_comments()->moderated,
        'updates' => ['core' => (bool)array_filter((array)(get_core_updates() ?: []), function ($u) { return is_object($u) && ($u->response ?? '') === 'upgrade'; }), 'plugins' => count(get_plugin_updates()), 'themes' => count(get_theme_updates())],
        'maintenance_mode' => !empty(get_option('scmcp_maintenance')['on']),
        'sitechat' => ['read_only' => $s['read_only'], 'confirmations' => $s['require_confirm'], 'switches' => array_intersect_key($s, array_flip(['allow_delete', 'allow_extensions', 'allow_core', 'allow_users', 'allow_options', 'allow_rest', 'allow_sql_read', 'allow_sql_write', 'allow_files']))],
      ];
    }]);

  scmcp_tool(['name' => 'site_health', 'title' => 'Site health check', 'cap' => 'manage_options',
    'desc' => 'Health report: pending updates (core/plugins/themes with versions), HTTPS, debug mode, cron, PHP limits, database size, object cache, inactive plugins, and recent PHP errors if logging is on.',
    'run' => function () {
      scmcp_admin_includes(); global $wpdb;
      wp_update_plugins(); wp_update_themes();
      $plugins = []; foreach (get_plugin_updates() as $f => $p) $plugins[] = ['plugin' => $p->Name, 'from' => $p->Version, 'to' => $p->update->new_version];
      $themes = []; foreach (get_theme_updates() as $s => $t) $themes[] = ['theme' => $t->get('Name'), 'from' => $t->get('Version'), 'to' => $t->update['new_version']];
      $core = array_values(array_filter(array_map(function ($u) { return $u->response === 'upgrade' ? $u->current : null; }, (array)get_core_updates())));
      $inactive = array_values(array_diff(array_keys(get_plugins()), (array)get_option('active_plugins', [])));
      $size = $wpdb->get_var($wpdb->prepare('SELECT ROUND(SUM(data_length+index_length)/1048576,1) FROM information_schema.tables WHERE table_schema=%s', DB_NAME));
      $cronLate = 0; foreach ((array)_get_cron_array() as $ts => $x) if ($ts < time() - 3600) $cronLate++;
      return [
        'updates' => ['core' => $core, 'plugins' => $plugins, 'themes' => $themes],
        'https' => is_ssl() || strpos(home_url(), 'https://') === 0, 'debug' => ['WP_DEBUG' => WP_DEBUG, 'WP_DEBUG_LOG' => (bool)WP_DEBUG_LOG, 'WP_DEBUG_DISPLAY' => (bool)WP_DEBUG_DISPLAY],
        'cron' => ['disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON, 'overdue_events' => $cronLate],
        'php' => ['version' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'), 'max_execution_time' => ini_get('max_execution_time'), 'upload_max_filesize' => ini_get('upload_max_filesize')],
        'wp_memory_limit' => WP_MEMORY_LIMIT, 'database_mb' => (float)$size, 'object_cache' => wp_using_ext_object_cache(),
        'inactive_plugins' => $inactive, 'autoload_options_kb' => (int)round($wpdb->get_var("SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')") / 1024),
        'file_editing_disabled' => defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS,
      ];
    }]);

  // ── Settings & options ──
  $core_settings = ['blogname', 'blogdescription', 'admin_email', 'timezone_string', 'date_format', 'time_format', 'start_of_week', 'WPLANG', 'posts_per_page', 'posts_per_rss', 'show_on_front', 'page_on_front', 'page_for_posts', 'blog_public',
    'default_comment_status', 'default_ping_status', 'comment_moderation', 'comment_registration', 'close_comments_for_old_posts', 'thread_comments', 'users_can_register', 'default_role', 'permalink_structure', 'category_base', 'tag_base', 'site_icon', 'default_category', 'rss_use_excerpt', 'uploads_use_yearmonth_folders', 'thumbnail_size_w', 'thumbnail_size_h', 'medium_size_w', 'large_size_w'];

  scmcp_tool(['name' => 'settings_get', 'title' => 'Get WordPress settings', 'cap' => 'manage_options',
    'desc' => 'Read the core settings (General, Reading, Discussion, Media, Permalinks): site title, tagline, homepage, posts page, search visibility, comments, timezone, permalink structure, etc.',
    'run' => function () use ($core_settings) { $o = []; foreach ($core_settings as $k) $o[$k] = get_option($k); return $o; }]);

  scmcp_tool(['name' => 'settings_update', 'title' => 'Change WordPress settings', 'cap' => 'manage_options', 'mode' => 'danger', 'req' => ['settings'],
    'desc' => 'Change core settings, e.g. {"blogname":"New title","show_on_front":"page","page_on_front":12,"blog_public":1,"permalink_structure":"/%postname%/"}. Allowed keys: same as settings_get.',
    'props' => ['settings' => ['type' => 'object']],
    'run' => function ($a) use ($core_settings) {
      $done = [];
      foreach ((array)$a['settings'] as $k => $v) {
        if (!in_array($k, $core_settings, true)) scmcp_fail("Setting '$k' is not a core setting. Use option_update for plugin settings.");
        if ($k === 'admin_email' && !is_email($v)) scmcp_fail('Invalid email');
        update_option($k, is_string($v) ? sanitize_option($k, $v) : $v);
        $done[$k] = get_option($k);
      }
      if (isset($done['permalink_structure']) || isset($done['category_base']) || isset($done['tag_base'])) flush_rewrite_rules(false);
      return ['updated' => $done];
    }]);

  scmcp_tool(['name' => 'option_get', 'title' => 'Read any option', 'cap' => 'manage_options', 'req' => ['name'],
    'desc' => 'Read any WordPress option, including plugin settings (e.g. wp_rocket_settings, wpseo_titles, rank-math-options-titles, jetpack_active_modules, woocommerce_*). Secrets are hidden.',
    'props' => ['name' => ['type' => 'string']],
    'run' => function ($a) {
      if (strpos($a['name'], 'scmcp_') === 0) scmcp_fail('SiteChat settings can only be changed in the WordPress dashboard');
      $v = get_option($a['name'], null);
      if (is_array($v)) { array_walk_recursive($v, function (&$x, $k) { $x = scmcp_redact($k, $x); }); }
      else $v = scmcp_redact($a['name'], $v);
      return ['name' => $a['name'], 'exists' => $v !== null, 'value' => $v];
    }]);

  scmcp_tool(['name' => 'option_search', 'title' => 'Find options', 'cap' => 'manage_options', 'req' => ['pattern'],
    'desc' => 'Find option names containing text, e.g. "rocket", "litespeed", "wpseo", "rank", "jetpack", "woocommerce". Returns names and sizes.',
    'props' => ['pattern' => ['type' => 'string']],
    'run' => function ($a) { global $wpdb; return $wpdb->get_results($wpdb->prepare("SELECT option_name AS name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name LIMIT 200", '%' . $wpdb->esc_like($a['pattern']) . '%', '\_transient%', '\_site\_transient%'), ARRAY_A); }]);

  scmcp_tool(['name' => 'option_update', 'title' => 'Change any option', 'cap' => 'manage_options', 'mode' => 'danger', 'gate' => 'allow_options', 'req' => ['name', 'value'],
    'desc' => 'Set any option (plugin settings etc.). For array options pass merge=true with only the keys to change, e.g. name=wp_rocket_settings, value={"minify_css":1}, merge=true. Read it with option_get first. Site URL options cannot be changed here.',
    'props' => ['name' => ['type' => 'string'], 'value' => ['description' => 'New value (string, number, bool, object/array)'], 'merge' => ['type' => 'boolean', 'description' => 'Merge into an existing array option instead of replacing it']],
    'run' => function ($a) {
      $n = $a['name'];
      if (in_array($n, ['siteurl', 'home', 'active_plugins', 'template', 'stylesheet', $GLOBALS['wpdb']->prefix . 'user_roles', 'cron', 'db_version'], true) || strpos($n, 'scmcp_') === 0) scmcp_fail("'$n' is protected. Use the dedicated tool (plugin_toggle, theme_activate, settings_update) or the dashboard.");
      $v = $a['value'];
      if (scmcp_bool($a, 'merge')) { $cur = get_option($n, []); if (!is_array($cur)) scmcp_fail('Existing option is not an array; use merge=false'); $v = array_replace_recursive($cur, (array)$v); }
      update_option($n, $v);
      return ['name' => $n, 'saved' => true, 'note' => 'Purge the cache (cache_purge) if this affects the front end.'];
    }]);

  // ── Plugins ──
  scmcp_tool(['name' => 'plugins_list', 'title' => 'List plugins', 'cap' => 'activate_plugins',
    'desc' => 'All installed plugins with version, active status, available update and auto-update status.',
    'props' => ['status' => ['type' => 'string', 'enum' => ['all', 'active', 'inactive', 'updates']]],
    'run' => function ($a) {
      scmcp_admin_includes(); wp_update_plugins();
      $out = []; foreach (get_plugins() as $f => $d) { $i = scmcp_plugin_info($f, $d); $s = scmcp_arg($a, 'status', 'all');
        if ($s === 'active' && !$i['active'] || $s === 'inactive' && $i['active'] || $s === 'updates' && !$i['update_available']) continue; $out[] = $i; }
      return $out;
    }]);

  scmcp_tool(['name' => 'plugin_toggle', 'title' => 'Activate / deactivate a plugin', 'cap' => 'activate_plugins', 'mode' => 'danger', 'req' => ['plugin', 'active'],
    'desc' => 'Activate (active=true) or deactivate (active=false) an installed plugin by slug, file or name. Deactivating can change how the site works.',
    'props' => ['plugin' => ['type' => 'string'], 'active' => ['type' => 'boolean']],
    'run' => function ($a) {
      $f = scmcp_find_plugin($a['plugin']);
      if ($f === plugin_basename(SCMCP_FILE)) scmcp_fail('SiteChat MCP cannot deactivate itself (it would cut this connection). Do it from the dashboard.');
      if (scmcp_bool($a, 'active')) scmcp_wp(activate_plugin($f)); else deactivate_plugins($f);
      return scmcp_plugin_info($f);
    }]);

  scmcp_tool(['name' => 'plugin_install', 'title' => 'Install a plugin', 'cap' => 'install_plugins', 'mode' => 'danger', 'gate' => 'allow_extensions', 'req' => ['source'],
    'desc' => 'Install a plugin from the WordPress.org directory (source = slug like "wordpress-seo") or from a .zip URL. Set activate=true to activate it.',
    'props' => ['source' => ['type' => 'string'], 'activate' => ['type' => 'boolean']],
    'run' => function ($a) {
      scmcp_fs_ready(); require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
      $src = trim($a['source']);
      if (!preg_match('#^https?://#', $src)) {
        $info = plugins_api('plugin_information', ['slug' => sanitize_key($src), 'fields' => ['sections' => false]]);
        if (is_wp_error($info)) scmcp_fail('Not found on WordPress.org: ' . $src . '. Try plugins_search.');
        $src = $info->download_link;
      }
      $skin = new WP_Ajax_Upgrader_Skin(); $up = new Plugin_Upgrader($skin);
      scmcp_upgrader_result($up->install($src), $skin, 'install the plugin');
      $file = $up->plugin_info();
      if (!$file) scmcp_fail('Installed, but could not find the plugin file');
      if (scmcp_bool($a, 'activate')) scmcp_wp(activate_plugin($file));
      return scmcp_plugin_info($file);
    }]);

  scmcp_tool(['name' => 'plugin_update', 'title' => 'Update plugins', 'cap' => 'update_plugins', 'mode' => 'danger', 'gate' => 'allow_extensions', 'req' => ['plugins'],
    'desc' => 'Update one or more plugins to the latest version (plugins = list of slugs/names, or ["all"]). Suggest a backup first.',
    'props' => ['plugins' => ['type' => 'array', 'items' => ['type' => 'string']]],
    'run' => function ($a) {
      scmcp_fs_ready(); wp_update_plugins();
      $want = scmcp_list($a['plugins']);
      $files = in_array('all', $want, true) ? array_keys(get_plugin_updates()) : array_map('scmcp_find_plugin', $want);
      if (!$files) return ['message' => 'Everything is already up to date'];
      $skin = new WP_Ajax_Upgrader_Skin(); $up = new Plugin_Upgrader($skin);
      $res = $up->bulk_upgrade($files);
      $out = []; foreach ($files as $f) { $d = get_plugin_data(WP_PLUGIN_DIR . '/' . $f, false, false); $out[] = ['plugin' => $d['Name'], 'version_now' => $d['Version'], 'ok' => !empty($res[$f]) && !is_wp_error($res[$f])]; }
      return $out;
    }]);

  scmcp_tool(['name' => 'plugin_delete', 'title' => 'Delete a plugin', 'cap' => 'delete_plugins', 'mode' => 'danger', 'gate' => 'allow_extensions', 'req' => ['plugin'],
    'desc' => 'Permanently delete an inactive plugin and its files.', 'props' => ['plugin' => ['type' => 'string']],
    'run' => function ($a) { scmcp_fs_ready(); $f = scmcp_find_plugin($a['plugin']); if (is_plugin_active($f)) scmcp_fail('Deactivate it first'); if ($f === plugin_basename(SCMCP_FILE)) scmcp_fail('Cannot delete SiteChat MCP from here'); scmcp_wp(delete_plugins([$f])); return ['deleted' => $f]; }]);

  scmcp_tool(['name' => 'plugin_auto_update', 'title' => 'Turn plugin auto-updates on/off', 'cap' => 'update_plugins', 'mode' => 'write', 'gate' => 'allow_extensions', 'req' => ['plugin', 'enabled'],
    'desc' => 'Enable or disable automatic updates for a plugin.', 'props' => ['plugin' => ['type' => 'string'], 'enabled' => ['type' => 'boolean']],
    'run' => function ($a) { $f = scmcp_find_plugin($a['plugin']); $l = (array)get_site_option('auto_update_plugins', []); $l = scmcp_bool($a, 'enabled') ? array_unique(array_merge($l, [$f])) : array_values(array_diff($l, [$f])); update_site_option('auto_update_plugins', $l); return scmcp_plugin_info($f); }]);

  scmcp_tool(['name' => 'plugins_search', 'title' => 'Search the plugin directory', 'cap' => 'install_plugins', 'req' => ['search'],
    'desc' => 'Search WordPress.org for plugins (name, slug, rating, active installs, last updated) before installing one.',
    'props' => ['search' => ['type' => 'string']],
    'run' => function ($a) {
      require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
      $r = scmcp_wp(plugins_api('query_plugins', ['search' => $a['search'], 'per_page' => 12, 'fields' => ['short_description' => true, 'active_installs' => true, 'rating' => true, 'last_updated' => true, 'tested' => true]]));
      return array_map(function ($p) { $p = (array)$p; return ['slug' => $p['slug'], 'name' => html_entity_decode($p['name']), 'rating' => $p['rating'], 'active_installs' => $p['active_installs'], 'tested_up_to' => $p['tested'] ?? '', 'last_updated' => $p['last_updated'] ?? '', 'description' => $p['short_description'] ?? '']; }, $r->plugins);
    }]);

  // ── Themes ──
  scmcp_tool(['name' => 'themes_list', 'title' => 'List themes', 'cap' => 'switch_themes',
    'desc' => 'Installed themes with version, which is active, parent theme and available updates.',
    'run' => function () { scmcp_admin_includes(); wp_update_themes(); $u = get_site_transient('update_themes'); $cur = get_stylesheet(); $o = [];
      foreach (wp_get_themes() as $s => $t) $o[] = ['slug' => $s, 'name' => $t->get('Name'), 'version' => $t->get('Version'), 'active' => $s === $cur, 'parent' => $t->parent() ? $t->get_template() : null, 'update_available' => $u->response[$s]['new_version'] ?? null];
      return $o; }]);

  scmcp_tool(['name' => 'theme_activate', 'title' => 'Switch theme', 'cap' => 'switch_themes', 'mode' => 'danger', 'req' => ['theme'],
    'desc' => 'Activate a different installed theme. This changes the whole look of the site; menus/widgets may need re-assigning.', 'props' => ['theme' => ['type' => 'string', 'description' => 'Theme folder slug']],
    'run' => function ($a) { $t = wp_get_theme($a['theme']); if (!$t->exists()) scmcp_fail('Theme not installed'); switch_theme($t->get_stylesheet()); return ['active_theme' => $t->get('Name')]; }]);

  scmcp_tool(['name' => 'theme_install', 'title' => 'Install / update / delete a theme', 'cap' => 'install_themes', 'mode' => 'danger', 'gate' => 'allow_extensions', 'req' => ['action', 'theme'],
    'desc' => 'install (WordPress.org slug or .zip URL), update (slug or "all"), or delete (inactive theme slug).',
    'props' => ['action' => ['type' => 'string', 'enum' => ['install', 'update', 'delete']], 'theme' => ['type' => 'string']],
    'run' => function ($a) {
      scmcp_fs_ready(); $t = trim($a['theme']); $skin = new WP_Ajax_Upgrader_Skin(); $up = new Theme_Upgrader($skin);
      if ($a['action'] === 'install') {
        if (!preg_match('#^https?://#', $t)) { $info = themes_api('theme_information', ['slug' => sanitize_key($t)]); if (is_wp_error($info)) scmcp_fail('Theme not found on WordPress.org'); $t = $info->download_link; }
        scmcp_upgrader_result($up->install($t), $skin, 'install the theme'); return ['installed' => $up->theme_info() ? $up->theme_info()->get('Name') : true];
      }
      if ($a['action'] === 'update') { wp_update_themes(); $list = $t === 'all' ? array_keys(get_theme_updates()) : [$t]; if (!$list) return ['message' => 'Themes are up to date']; $r = $up->bulk_upgrade($list); return ['updated' => array_keys(array_filter((array)$r))]; }
      if ($t === get_stylesheet() || $t === get_template()) scmcp_fail('Cannot delete the active theme (or its parent)');
      scmcp_wp(delete_theme($t)); return ['deleted' => $t];
    }]);

  // ── Core ──
  scmcp_tool(['name' => 'core_update', 'title' => 'Update WordPress core', 'cap' => 'update_core', 'mode' => 'danger', 'gate' => 'allow_core',
    'desc' => 'Update WordPress itself to the latest version. Make sure a backup exists first.',
    'run' => function () {
      scmcp_fs_ready(); wp_version_check([], true); $u = find_core_update(false, false);
      if (!$u || $u->response !== 'upgrade') { $c = get_core_updates(); $u = $c[0] ?? null; if (!$u || $u->response !== 'upgrade') return ['message' => 'WordPress is already up to date']; }
      $skin = new WP_Ajax_Upgrader_Skin(); $up = new Core_Upgrader($skin); $r = $up->upgrade($u);
      if (is_wp_error($r)) scmcp_fail($r->get_error_message());
      return ['updated_to' => $r];
    }]);

  // ── Maintenance ──
  scmcp_tool(['name' => 'maintenance_mode', 'title' => 'Maintenance mode', 'cap' => 'manage_options', 'mode' => 'danger', 'req' => ['on'],
    'desc' => 'Turn a maintenance page on/off for visitors (logged-in editors still see the site). Optional title and message.',
    'props' => ['on' => ['type' => 'boolean'], 'title' => ['type' => 'string'], 'message' => ['type' => 'string']],
    'run' => function ($a) { $m = ['on' => scmcp_bool($a, 'on'), 'title' => scmcp_arg($a, 'title', 'We\'ll be back soon'), 'message' => scmcp_arg($a, 'message', 'We\'re doing some scheduled maintenance. Please check back shortly.')]; update_option('scmcp_maintenance', $m); if (function_exists('scmcp_purge_all')) scmcp_purge_all(); return $m; }]);

  // ── Cron & housekeeping ──
  scmcp_tool(['name' => 'cron_events', 'title' => 'Scheduled tasks (cron)', 'cap' => 'manage_options', 'mode' => 'write',
    'desc' => 'List scheduled WP-Cron events, or run one now with run=<hook name>.', 'props' => ['run' => ['type' => 'string']],
    'run' => function ($a) {
      if (!empty($a['run'])) { $ran = 0; foreach ((array)_get_cron_array() as $ts => $hooks) foreach ($hooks as $h => $evs) if ($h === $a['run']) foreach ($evs as $e) { do_action_ref_array($h, $e['args']); $ran++; break 3; } if (!$ran) scmcp_fail('No scheduled event with that hook'); return ['ran' => $a['run']]; }
      $o = []; foreach ((array)_get_cron_array() as $ts => $hooks) foreach ($hooks as $h => $evs) foreach ($evs as $e) $o[] = ['hook' => $h, 'next_run' => wp_date('Y-m-d H:i:s', $ts), 'overdue' => $ts < time(), 'schedule' => $e['schedule'] ?: 'once'];
      return $o;
    }]);

  scmcp_tool(['name' => 'cleanup', 'title' => 'Database cleanup', 'cap' => 'manage_options', 'mode' => 'danger', 'req' => ['what'],
    'desc' => 'Clean the database: expired_transients, all_transients, spam_comments, trashed_comments, trashed_posts, auto_drafts, old_revisions (keeps the latest 5 per post), orphan_meta, optimize_tables. Use dry_run=true to only count.',
    'props' => ['what' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['expired_transients', 'all_transients', 'spam_comments', 'trashed_comments', 'trashed_posts', 'auto_drafts', 'old_revisions', 'orphan_meta', 'optimize_tables']]], 'dry_run' => ['type' => 'boolean']],
    'run' => function ($a) {
      global $wpdb; $dry = scmcp_bool($a, 'dry_run'); $o = [];
      foreach (scmcp_list($a['what']) as $w) {
        switch ($w) {
          case 'expired_transients': $n = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like('_transient_timeout_') . '%', time())); if (!$dry) delete_expired_transients(true); break;
          case 'all_transients': $n = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'"); if (!$dry) $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'"); break;
          case 'spam_comments': case 'trashed_comments': $st = $w === 'spam_comments' ? 'spam' : 'trash'; $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved=%s", $st)); $n = count($ids); if (!$dry) foreach ($ids as $id) wp_delete_comment($id, true); break;
          case 'trashed_posts': case 'auto_drafts': $st = $w === 'trashed_posts' ? 'trash' : 'auto-draft'; $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status=%s", $st)); $n = count($ids); if (!$dry) foreach ($ids as $id) wp_delete_post($id, true); break;
          case 'old_revisions': $n = 0; foreach ($wpdb->get_col("SELECT DISTINCT post_parent FROM {$wpdb->posts} WHERE post_type='revision'") as $pid) { $revs = wp_get_post_revisions($pid, ['fields' => 'ids']); $old = array_slice(array_keys($revs), 5); $n += count($old); if (!$dry) foreach ($old as $r) wp_delete_post_revision($r); } break;
          case 'orphan_meta': $n = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.ID IS NULL"); if (!$dry) $wpdb->query("DELETE pm FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.ID IS NULL"); break;
          case 'optimize_tables': $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%')); $n = count($tables); if (!$dry) foreach ($tables as $t) $wpdb->query("OPTIMIZE TABLE `$t`"); break;
          default: $n = 0;
        }
        $o[$w] = $dry ? ['would_remove' => $n] : ['removed' => $n];
      }
      return $o;
    }]);

  // ── Database ──
  scmcp_tool(['name' => 'db_query', 'title' => 'Database query (read-only)', 'cap' => 'manage_options', 'gate' => 'allow_sql_read', 'req' => ['sql'],
    'desc' => 'Run a read-only SQL query (SELECT, SHOW, DESCRIBE, EXPLAIN). Use {prefix} for the table prefix, e.g. SELECT ID, post_title FROM {prefix}posts LIMIT 10. Max 500 rows. Password hashes and secrets are hidden.',
    'props' => ['sql' => ['type' => 'string']],
    'run' => function ($a) {
      if (stripos((string)($a['sql'] ?? $a['query'] ?? ''), 'scmcp_license') !== false) scmcp_fail('SiteChat license data cannot be read through the AI.', 'forbidden');
      global $wpdb; $sql = trim(str_replace('{prefix}', $wpdb->prefix, $a['sql']));
      if (!preg_match('/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql) || preg_match('/;\s*\S/', $sql) || preg_match('/\b(INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK)\b/i', $sql)) scmcp_fail('Only a single read-only SELECT/SHOW/DESCRIBE/EXPLAIN query is allowed here.');
      if (preg_match('/^SELECT/i', $sql) && !preg_match('/\bLIMIT\s+\d+/i', $sql)) $sql = rtrim($sql, '; ') . ' LIMIT 500';
      $rows = $wpdb->get_results($sql, ARRAY_A);
      if ($wpdb->last_error) scmcp_fail('SQL error: ' . $wpdb->last_error);
      foreach ($rows as &$r) foreach ($r as $k => &$v) { $v = scmcp_redact($k, $v); if ($k === 'user_pass' || $k === 'user_activation_key') $v = '•••••'; }
      return ['rows' => count($rows), 'data' => $rows];
    }]);

  scmcp_tool(['name' => 'db_write', 'title' => 'Database write query', 'cap' => 'manage_options', 'mode' => 'danger', 'gate' => 'allow_sql_write', 'req' => ['sql'],
    'desc' => 'Run one INSERT/UPDATE/DELETE/REPLACE query ({prefix} = table prefix). Dangerous: no undo. Prefer the dedicated tools. Backup first.',
    'props' => ['sql' => ['type' => 'string']],
    'run' => function ($a) {
      global $wpdb; $sql = trim(str_replace('{prefix}', $wpdb->prefix, $a['sql']));
      if (!preg_match('/^(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) || preg_match('/;\s*\S/', $sql)) scmcp_fail('Only a single INSERT/UPDATE/DELETE/REPLACE statement is allowed. No DROP/ALTER/TRUNCATE.');
      $n = $wpdb->query($sql); if ($n === false) scmcp_fail('SQL error: ' . $wpdb->last_error);
      wp_cache_flush(); return ['rows_affected' => $n];
    }]);

  // ── Files ──
  $safe_path = function ($rel) {
    $base = wp_normalize_path(realpath(ABSPATH));
    $p = wp_normalize_path($base . '/' . ltrim((string)$rel, '/'));
    $real = file_exists($p) ? wp_normalize_path(realpath($p)) : wp_normalize_path(realpath(dirname($p)) . '/' . basename($p));
    if (strpos($real, $base) !== 0) scmcp_fail('Path must be inside the WordPress folder');
    if (preg_match('#(^|/)wp-config\.php$|\.env$|/\.git/#', $real)) scmcp_fail('This file is off-limits for safety (credentials).');
    return $real;
  };

  scmcp_tool(['name' => 'files', 'title' => 'Browse & read files', 'cap' => 'manage_options', 'gate' => 'allow_files',
    'desc' => 'List a folder or read a text file inside WordPress (paths relative to the WordPress root, e.g. wp-content/themes/astra-child/style.css or .htaccess). Also reads wp-content/debug.log (use tail).',
    'props' => ['path' => ['type' => 'string'], 'tail' => ['type' => 'integer', 'description' => 'Only the last N lines']],
    'run' => function ($a) use ($safe_path) {
      $p = $safe_path(scmcp_arg($a, 'path', ''));
      if (is_dir($p)) { $o = []; foreach (array_slice(scandir($p), 0, 500) as $f) { if ($f === '.' || $f === '..') continue; $fp = $p . '/' . $f; $o[] = ['name' => $f, 'type' => is_dir($fp) ? 'dir' : 'file', 'size' => is_file($fp) ? filesize($fp) : null, 'modified' => wp_date('Y-m-d H:i', filemtime($fp))]; } return $o; }
      if (!is_file($p)) scmcp_fail('Not found');
      if (filesize($p) > 2 * MB_IN_BYTES && empty($a['tail'])) scmcp_fail('File is large; pass tail=200 to read the end');
      if (!empty($a['tail'])) { $lines = @file($p) ?: []; return ['path' => $a['path'], 'content' => implode('', array_slice($lines, -max(1, (int)$a['tail'])))]; }
      return ['path' => $a['path'], 'content' => file_get_contents($p)];
    }]);

  scmcp_tool(['name' => 'file_write', 'title' => 'Edit a file', 'cap' => 'manage_options', 'mode' => 'danger', 'gate' => 'allow_files', 'req' => ['path', 'content'],
    'desc' => 'Create or overwrite a text file (theme/child-theme files, custom CSS/JS, .htaccess, robots.txt). A backup copy (.scmcp-bak) of the previous version is kept. PHP files are syntax-checked first where possible. Mistakes in PHP or .htaccess can take the site down.',
    'props' => ['path' => ['type' => 'string'], 'content' => ['type' => 'string']],
    'run' => function ($a) use ($safe_path) {
      if (defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) scmcp_fail('File editing is disabled in wp-config.php (DISALLOW_FILE_EDIT)');
      scmcp_admin_includes();
      $p = $safe_path($a['path']);
      if (preg_match('#^' . preg_quote(wp_normalize_path(realpath(ABSPATH)), '#') . '/(wp-admin|wp-includes)/#', $p)) scmcp_fail('WordPress core files cannot be edited');
      if (substr($p, -4) === '.php' && function_exists('exec') && is_callable('exec')) {
        $tmp = wp_tempnam('scmcp'); file_put_contents($tmp, $a['content']); $out = []; $code = 0;
        @exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $code); @unlink($tmp);
        if ($code !== 0 && $out && stripos(implode(' ', $out), 'No syntax errors') === false) scmcp_fail('PHP syntax error, file NOT saved: ' . implode(' ', $out));
      }
      if (file_exists($p)) copy($p, $p . '.scmcp-bak');
      if (!is_dir(dirname($p))) wp_mkdir_p(dirname($p));
      if (file_put_contents($p, $a['content']) === false) scmcp_fail('Could not write the file (permissions)');
      return ['saved' => $a['path'], 'bytes' => strlen($a['content']), 'backup' => file_exists($p . '.scmcp-bak') ? $a['path'] . '.scmcp-bak' : null];
    }]);

  // ── Activity log ──
  scmcp_tool(['name' => 'activity_log', 'title' => 'SiteChat activity log', 'cap' => 'manage_options',
    'desc' => 'What AI connections did on this site: time, connection, tool, type (read/change/destructive), result (done, failed, blocked, asked to confirm, rejected sign-in) and details. Filter by connection id (from sessions_list), changes_only, status, tool, search text or since (date).',
    'props' => ['limit' => ['type' => 'integer'], 'connection' => ['type' => 'string'], 'changes_only' => ['type' => 'boolean'], 'errors_only' => ['type' => 'boolean'],
      'status' => ['type' => 'string', 'enum' => ['ok', 'error', 'blocked', 'confirm', 'auth_failed', 'rate_limited']], 'tool' => ['type' => 'string'], 'search' => ['type' => 'string'], 'since' => ['type' => 'string', 'description' => 'YYYY-MM-DD']],
    'run' => function ($a) {
      global $wpdb;
      [$w, $p] = scmcp_log_filters(['client' => scmcp_arg($a, 'connection'), 'kind' => scmcp_bool($a, 'changes_only') ? 'changes' : '', 'status' => scmcp_arg($a, 'status'), 'tool' => scmcp_arg($a, 'tool'), 'q' => scmcp_arg($a, 'search'), 'from' => scmcp_arg($a, 'since')]);
      if (scmcp_bool($a, 'errors_only')) $w .= ($w ? ' AND' : 'WHERE') . " ok=0 AND status<>'confirm'";
      $sql = "SELECT ts AS time_utc, client AS connection, client_id AS connection_id, tool, kind AS type, status AS result, args, message, ip, ms FROM {$wpdb->prefix}scmcp_log $w ORDER BY id DESC LIMIT " . min(200, max(1, scmcp_int($a, 'limit', 30)));
      $rows = $p ? $wpdb->get_results($wpdb->prepare($sql, $p), ARRAY_A) : $wpdb->get_results($sql, ARRAY_A);
      foreach ($rows as &$r) $r['args'] = json_decode((string)$r['args'], true);
      return $rows;
    }]);

  scmcp_tool(['name' => 'sessions_list', 'title' => 'Connected apps & keys', 'cap' => 'manage_options', 'module' => 'system',
    'desc' => 'Lists every AI connection to this site (OAuth apps, connection keys, secret URL): name, type, status (active now / idle / paused / ended), access level, which user it acts as, last activity and IP, and usage (actions today, total, changes, failures). Read-only: pausing, permissions and revoking are done by the site owner in Settings → SiteChat MCP → Sessions.',
    'props' => ['include_ended' => ['type' => 'boolean']],
    'run' => function ($a) {
      $out = [];
      foreach (scmcp_sessions(scmcp_bool($a, 'include_ended')) as $x) {
        $u = get_userdata($x->user_id);
        $out[] = ['connection_id' => $x->client_id, 'name' => $x->name, 'type' => $x->type, 'status' => !$x->live ? 'ended' : (!empty($x->meta['paused']) ? 'paused' : ($x->active ? 'active now' : 'idle')),
          'access' => $x->meta['level'] . ($x->meta['level'] === 'custom' ? ' (' . implode(', ', (array)$x->meta['modules']) . ')' : ''), 'ip_allowlist' => $x->meta['ips'] ?: null, 'acts_as' => $u ? $u->user_login : null,
          'last_activity_utc' => $x->last, 'last_ip' => $x->ip, 'actions_24h' => $x->calls_day, 'actions_total' => $x->calls, 'changes' => $x->changes, 'failed_or_blocked' => $x->errors,
          'expires' => $x->expires ? gmdate('Y-m-d H:i', $x->expires) : null, 'this_connection' => ($GLOBALS['scmcp_client_id'] ?? '') === $x->client_id];
      }
      return ['connections' => $out, 'manage' => admin_url('options-general.php?page=sitechat-mcp&tab=sessions')];
    }]);
});
