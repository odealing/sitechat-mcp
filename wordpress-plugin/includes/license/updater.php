<?php
if (!defined('ABSPATH')) exit;

/**
 * Native WordPress updates from the API Manager ("update" and "information" actions, JSON).
 * - New versions appear in Dashboard → Updates and on the Plugins screen; auto-updates work when enabled.
 * - The download URL ("package") is issued by the license server only for an active key; it is never shown publicly.
 * - Updates replace plugin files only. Settings, MCP credentials and the license live in the database and are kept.
 * - The plugin header "Update URI: https://odealing.com/" stops WordPress.org from ever offering a same-named plugin.
 * Multisite: updates are network-wide, so the main site's license is used for update checks.
 */

const SCMCP_UPDATE_TTL = 12 * HOUR_IN_SECONDS;

/** License data to use for update requests (main site on multisite). */
function scmcp_update_credentials() {
  $read = function () { $l = scmcp_license_get(); return ['key' => scmcp_license_entitled() ? scmcp_license_key() : '', 'product_id' => (int)$l['product_id'], 'instance' => (string)$l['instance']]; };
  if (is_multisite() && !is_main_site()) { switch_to_blog(get_main_site_id()); $c = $read(); restore_current_blog(); return $c; }
  return $read();
}

function scmcp_default_product_id() { $p = array_keys(scmcp_license_products()); return (int)reset($p); }

/** Fetch (cached) update info. Returns array package data or null. */
function scmcp_update_info($force = false) {
  $c = get_site_transient('scmcp_update_info');
  if (!$force && is_array($c)) return $c['package'] ?? null;
  $cr = scmcp_update_credentials();
  $pid = $cr['product_id'] ?: scmcp_default_product_id();
  $r = SCMCP_License_Client::update($cr['key'], $pid, $cr['instance']);
  $pkg = null; $err = '';
  if ($r['ok'] && !empty($r['body']['success']) && isset($r['body']['data']['package']) && is_array($r['body']['data']['package'])) $pkg = $r['body']['data']['package'];
  elseif ($r['ok']) $err = SCMCP_License_Client::error_text($r['body']);
  else $err = $r['message'];
  // on failure cache briefly so a dead server isn't hammered by every admin page
  set_site_transient('scmcp_update_info', ['package' => $pkg, 'checked' => time(), 'error' => $err, 'authenticated' => (bool)$cr['key']], $pkg ? SCMCP_UPDATE_TTL : HOUR_IN_SECONDS);
  return $pkg;
}

function scmcp_update_status() {
  $c = get_site_transient('scmcp_update_info');
  $pkg = is_array($c) ? ($c['package'] ?? null) : null;
  $latest = $pkg['new_version'] ?? null;
  return ['installed' => SCMCP_VERSION, 'latest' => $latest, 'available' => $latest && version_compare($latest, SCMCP_VERSION, '>'), 'checked' => $c['checked'] ?? null, 'error' => $c['error'] ?? '', 'can_download' => !empty($pkg['package'])];
}

add_filter('pre_set_site_transient_update_plugins', function ($t) {
  if (!is_object($t) || empty($t->checked)) return $t;
  $file = plugin_basename(SCMCP_FILE);
  $pkg = scmcp_update_info(false);
  if (!$pkg || empty($pkg['new_version'])) return $t;
  $item = (object)[
    'id' => 'odealing.com/sitechat-mcp', 'slug' => 'sitechat-mcp', 'plugin' => $file,
    'new_version' => (string)$pkg['new_version'], 'url' => (string)($pkg['url'] ?? 'https://odealing.com/'),
    'package' => scmcp_license_entitled_for_updates() ? (string)($pkg['package'] ?? '') : '',
    'tested' => (string)($pkg['tested'] ?? ''), 'requires' => (string)($pkg['requires'] ?? ''), 'requires_php' => (string)($pkg['requires_php'] ?? ''),
    'upgrade_notice' => wp_strip_all_tags((string)($pkg['upgrade_notice'] ?? '')), 'icons' => [], 'banners' => [],
  ];
  if (version_compare($item->new_version, SCMCP_VERSION, '>')) { $t->response[$file] = $item; unset($t->no_update[$file]); }
  else { $t->no_update[$file] = $item; unset($t->response[$file]); }
  return $t;
}, 21);

/** WordPress 5.8+ "Update URI" mechanism: core asks the host named in the plugin header (odealing.com) for updates. */
add_filter('update_plugins_odealing.com', function ($update, $plugin_data, $plugin_file) {
  if ($plugin_file !== plugin_basename(SCMCP_FILE)) return $update;
  $pkg = scmcp_update_info(false);
  if (!$pkg || empty($pkg['new_version'])) return $update;
  return ['id' => 'odealing.com/sitechat-mcp', 'slug' => 'sitechat-mcp', 'version' => (string)$pkg['new_version'], 'url' => (string)($pkg['url'] ?? 'https://odealing.com/'),
    'package' => scmcp_license_entitled_for_updates() ? (string)($pkg['package'] ?? '') : '', 'tested' => (string)($pkg['tested'] ?? ''), 'requires_php' => (string)($pkg['requires_php'] ?? ''),
    'upgrade_notice' => wp_strip_all_tags((string)($pkg['upgrade_notice'] ?? '')), 'icons' => [], 'banners' => []];
}, 10, 3);

/** On multisite subsites, entitlement for updates follows the main site. */
function scmcp_license_entitled_for_updates() {
  if (is_multisite() && !is_main_site()) { switch_to_blog(get_main_site_id()); $ok = scmcp_license_entitled(); restore_current_blog(); return $ok; }
  return scmcp_license_entitled();
}

/** "View details": plugin information from the JSON "information" action (never unserialized). */
add_filter('plugins_api', function ($res, $action, $args) {
  if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'sitechat-mcp') return $res;
  $cr = scmcp_update_credentials();
  $r = SCMCP_License_Client::information($cr['key'], $cr['product_id'] ?: scmcp_default_product_id(), $cr['instance']);
  if (!$r['ok'] || empty($r['body']['success']) || empty($r['body']['data']['info'])) {
    return new WP_Error('scmcp_info', 'Plugin details are not available right now' . ($r['ok'] ? ': ' . SCMCP_License_Client::error_text($r['body']) : ' (license server unreachable).'));
  }
  $i = (array)$r['body']['data']['info'];
  $sections = array_map('wp_kses_post', (array)($i['sections'] ?? []));
  $pkg = scmcp_update_info(false);
  return (object)[
    'name' => sanitize_text_field($i['name'] ?? 'SiteChat MCP'), 'slug' => 'sitechat-mcp', 'version' => sanitize_text_field($i['version'] ?? ''),
    'author' => wp_kses_post($i['author'] ?? '<a href="https://odealing.com/">ODealing</a>'), 'homepage' => esc_url_raw($i['homepage'] ?? 'https://odealing.com/'),
    'requires' => sanitize_text_field($i['requires'] ?? ''), 'tested' => sanitize_text_field($i['tested'] ?? ''), 'requires_php' => sanitize_text_field($i['requires_php'] ?? ''),
    'last_updated' => sanitize_text_field($i['last_updated'] ?? ''), 'active_installs' => (int)($i['active_installs'] ?? 0),
    'sections' => $sections ?: ['description' => 'Manage WordPress from ChatGPT and Claude.'],
    'download_link' => scmcp_license_entitled_for_updates() ? (string)($pkg['package'] ?? '') : '',
    'banners' => [], 'icons' => [],
  ];
}, 10, 3);

/** Defense in depth: never start a commercial package download without an entitled license. */
add_filter('upgrader_pre_download', function ($reply, $package, $upgrader) {
  if (!is_string($package) || $package === '') return $reply;
  $store = wp_parse_url(defined('SCMCP_LICENSE_API_URL') ? SCMCP_LICENSE_API_URL : 'https://odealing.com/', PHP_URL_HOST);
  $host = wp_parse_url($package, PHP_URL_HOST);
  $isOurs = isset($upgrader->skin->plugin) ? $upgrader->skin->plugin === plugin_basename(SCMCP_FILE) : ($host === $store && stripos($package, 'sitechat') !== false);
  if ($isOurs && !scmcp_license_entitled_for_updates()) return new WP_Error('scmcp_license_required', 'SiteChat MCP updates need an active license. Renew or activate it in Settings → SiteChat MCP → License.');
  return $reply;
}, 10, 3);

/** "View details" link on the Plugins screen for this plugin. */
add_filter('plugin_row_meta', function ($links, $file) {
  if ($file !== plugin_basename(SCMCP_FILE)) return $links;
  $links[] = sprintf('<a href="%s" class="thickbox open-plugin-details-modal">%s</a>', esc_url(network_admin_url('plugin-install.php?tab=plugin-information&plugin=sitechat-mcp&TB_iframe=true&width=600&height=550')), esc_html__('View details', 'sitechat-mcp'));
  $links[] = '<a href="' . esc_url(admin_url('options-general.php?page=sitechat-mcp&tab=license')) . '">' . esc_html__('License', 'sitechat-mcp') . '</a>';
  return $links;
}, 10, 2);

/** After an update, refresh caches; database upgrades run through the existing version check (data is never reset). */
add_action('upgrader_process_complete', function ($up, $opts) {
  if (($opts['type'] ?? '') === 'plugin' && in_array(plugin_basename(SCMCP_FILE), (array)($opts['plugins'] ?? []), true)) delete_site_transient('scmcp_update_info');
}, 10, 2);
