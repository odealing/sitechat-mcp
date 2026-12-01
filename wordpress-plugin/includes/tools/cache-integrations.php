<?php
if (!defined('ABSPATH')) exit;

/** Purge every page cache we can find. $scope: all | post | url */
function scmcp_purge($scope = 'all', $target = null) {
  $done = [];
  $post = $scope === 'post' ? (int)$target : 0;
  $url = $scope === 'url' ? (string)$target : ($post ? get_permalink($post) : '');
  $try = function ($name, $fn) use (&$done) { try { $fn(); $done[] = $name; } catch (Throwable $e) { $done[] = "$name (failed: {$e->getMessage()})"; } };

  if (function_exists('rocket_clean_domain')) $try('WP Rocket', function () use ($scope, $post, $url) {
    if ($scope === 'all') { rocket_clean_domain(); if (function_exists('rocket_clean_minify')) rocket_clean_minify(); }
    elseif ($post) rocket_clean_post($post); else rocket_clean_files([$url]);
  });
  if (defined('LSCWP_V') || has_action('litespeed_purge_all')) $try('LiteSpeed Cache', function () use ($scope, $post, $url) {
    if ($scope === 'all') do_action('litespeed_purge_all'); elseif ($post) do_action('litespeed_purge_post', $post); else do_action('litespeed_purge_url', $url);
  });
  if (function_exists('w3tc_flush_all')) $try('W3 Total Cache', function () use ($scope, $post, $url) {
    if ($scope === 'all') w3tc_flush_all(); elseif ($post && function_exists('w3tc_flush_post')) w3tc_flush_post($post); elseif (function_exists('w3tc_flush_url')) w3tc_flush_url($url);
  });
  if (function_exists('wp_cache_clear_cache')) $try('WP Super Cache', function () use ($scope, $post) {
    if ($scope === 'all' || !$post) wp_cache_clear_cache(); elseif (function_exists('wpsc_delete_post_cache')) wpsc_delete_post_cache($post); else wp_cache_post_change($post);
  });
  if (isset($GLOBALS['wp_fastest_cache']) || has_action('wpfc_clear_all_cache')) $try('WP Fastest Cache', function () use ($scope, $post) {
    if ($scope === 'all' || !$post) do_action('wpfc_clear_all_cache', true); else do_action('wpfc_clear_post_cache_by_id', false, $post);
  });
  if (class_exists('autoptimizeCache') && $scope === 'all') $try('Autoptimize', function () { autoptimizeCache::clearall(); });
  if (function_exists('sg_cachepress_purge_cache')) $try('SiteGround Optimizer', function () use ($scope, $url) { $scope === 'all' ? sg_cachepress_purge_cache() : sg_cachepress_purge_cache($url); });
  if (class_exists('Breeze_PurgeCache') || defined('BREEZE_VERSION')) $try('Breeze', function () { do_action('breeze_clear_all_cache'); });
  if (defined('WPHB_VERSION')) $try('Hummingbird', function () use ($scope, $post) { $scope === 'all' || !$post ? do_action('wphb_clear_page_cache') : do_action('wphb_clear_page_cache', $post); });
  if (function_exists('WP_Optimize') && class_exists('WPO_Page_Cache')) $try('WP-Optimize', function () use ($scope, $post) { $scope === 'all' || !$post ? WP_Optimize()->get_page_cache()->purge() : WPO_Page_Cache::delete_single_post_cache($post); });
  if (has_action('rt_nginx_helper_purge_all') || defined('NGINX_HELPER_BASEPATH')) $try('Nginx Helper', function () { do_action('rt_nginx_helper_purge_all'); });
  if (class_exists('Cache_Enabler')) $try('Cache Enabler', function () use ($scope, $post) { $scope === 'all' || !$post ? do_action('cache_enabler_clear_complete_cache') : do_action('cache_enabler_clear_page_cache_by_post', $post); });
  if (class_exists('FlyingPress\Purge')) $try('FlyingPress', function () use ($scope, $url) { $scope === 'all' ? \FlyingPress\Purge::purge_everything() : \FlyingPress\Purge::purge_url($url); });
  if (class_exists('comet_cache') && method_exists('comet_cache', 'clear')) $try('Comet Cache', function () { comet_cache::clear(); });
  if (function_exists('powered_cache_flush')) $try('Powered Cache', function () { powered_cache_flush(); });
  if (class_exists('Swift_Performance_Cache')) $try('Swift Performance', function () { Swift_Performance_Cache::clear_all_cache(); });
  // Managed hosting caches
  if (class_exists('WpeCommon')) $try('WP Engine', function () { if (method_exists('WpeCommon', 'purge_memcached')) WpeCommon::purge_memcached(); if (method_exists('WpeCommon', 'purge_varnish_cache')) WpeCommon::purge_varnish_cache(); });
  if (isset($GLOBALS['kinsta_cache']) && is_object($GLOBALS['kinsta_cache']) && !empty($GLOBALS['kinsta_cache']->kinsta_cache_purge)) $try('Kinsta', function () { $GLOBALS['kinsta_cache']->kinsta_cache_purge->purge_complete_caches(); });
  if (class_exists('\WPaaS\Plugin')) $try('GoDaddy', function () { do_action('wpaas_purge_cache'); });
  wp_cache_flush(); $done[] = 'WordPress object cache';
  if ($post) clean_post_cache($post);
  return $done;
}
function scmcp_purge_all() { return scmcp_purge('all'); }

add_action('scmcp_register_tools', function () {

  scmcp_tool(['name' => 'cache_purge', 'title' => 'Clear cache', 'cap' => 'edit_posts', 'mode' => 'write',
    'desc' => 'Clear page cache in every cache plugin found (WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround, Breeze, Hummingbird, WP-Optimize, Nginx Helper, Cache Enabler, FlyingPress, Autoptimize, WP Engine, Kinsta…) plus the object cache. scope: all (default), post (target = post ID) or url (target = URL). opcache=true also resets PHP OPcache.',
    'props' => ['scope' => ['type' => 'string', 'enum' => ['all', 'post', 'url']], 'target' => ['type' => ['string', 'integer']], 'opcache' => ['type' => 'boolean']],
    'run' => function ($a) {
      $scope = scmcp_arg($a, 'scope', 'all');
      if ($scope !== 'all' && empty($a['target'])) scmcp_fail('target is required for scope post/url');
      if ($scope === 'all' && !current_user_can('manage_options')) scmcp_fail('Clearing the whole cache needs an administrator');
      $done = scmcp_purge($scope, $a['target'] ?? null);
      if (scmcp_bool($a, 'opcache') && function_exists('opcache_reset')) { opcache_reset(); $done[] = 'PHP OPcache'; }
      return ['cleared' => $done, 'scope' => $scope];
    }]);

  scmcp_tool(['name' => 'cache_settings', 'title' => 'Cache plugin settings', 'cap' => 'manage_options', 'mode' => 'write', 'req' => ['plugin'],
    'desc' => 'Read or change cache/performance plugin settings. plugin: wp-rocket, litespeed, w3tc. Without settings it returns the current settings; with settings={key:value} it saves them and clears the cache. Examples — WP Rocket: minify_css, minify_js, delay_js, defer_all_js, lazyload, cache_mobile, remove_unused_css. LiteSpeed: cache, css_min, js_min, optm-css_comb… (litespeed returns the exact key names). W3TC: pgcache.enabled, minify.enabled, browsercache.enabled, dbcache.enabled.',
    'props' => ['plugin' => ['type' => 'string', 'enum' => ['wp-rocket', 'litespeed', 'w3tc']], 'settings' => ['type' => 'object'], 'filter' => ['type' => 'string', 'description' => 'Only show keys containing this text']],
    'run' => function ($a) {
      $pl = $a['plugin']; $set = (array)scmcp_arg($a, 'settings', []); $flt = (string)scmcp_arg($a, 'filter', '');
      $filter = function ($arr) use ($flt) { if ($flt === '') return $arr; return array_filter($arr, function ($k) use ($flt) { return stripos($k, $flt) !== false; }, ARRAY_FILTER_USE_KEY); };
      if ($set) { if (!scmcp_setting('allow_options')) scmcp_fail('Changing settings is switched off ("Allow changing raw options")'); scmcp_require_confirm($a, 'change cache plugin settings for the whole site'); }
      if ($pl === 'wp-rocket') {
        if (!function_exists('get_rocket_option')) scmcp_fail('WP Rocket is not active');
        $o = (array)get_option('wp_rocket_settings', []);
        if ($set) { update_option('wp_rocket_settings', array_merge($o, $set)); if (function_exists('rocket_generate_config_file')) rocket_generate_config_file(); if (function_exists('flush_rocket_htaccess')) flush_rocket_htaccess(); rocket_clean_domain(); $o = (array)get_option('wp_rocket_settings', []); }
        array_walk($o, function (&$v, $k) { $v = scmcp_redact($k, $v); });
        return ['plugin' => 'WP Rocket', 'settings' => $filter($o)];
      }
      if ($pl === 'litespeed') {
        if (!defined('LSCWP_V')) scmcp_fail('LiteSpeed Cache is not active');
        if ($set) {
          if (class_exists('\LiteSpeed\Conf') && method_exists('\LiteSpeed\Conf', 'cls')) \LiteSpeed\Conf::cls()->update_confs($set);
          else foreach ($set as $k => $v) update_option('litespeed.conf.' . $k, $v);
          do_action('litespeed_purge_all');
        }
        global $wpdb; $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'litespeed.conf.%'", ARRAY_A); $o = [];
        foreach ($rows as $r) { $k = substr($r['option_name'], 15); $o[$k] = scmcp_redact($k, maybe_unserialize($r['option_value'])); }
        return ['plugin' => 'LiteSpeed Cache', 'settings' => $filter($o)];
      }
      if ($pl === 'w3tc') {
        if (!class_exists('\W3TC\Dispatcher')) scmcp_fail('W3 Total Cache is not active');
        $c = \W3TC\Dispatcher::config();
        if ($set) { foreach ($set as $k => $v) $c->set($k, $v); $c->save(); if (function_exists('w3tc_flush_all')) w3tc_flush_all(); }
        $keys = ['pgcache.enabled', 'pgcache.engine', 'minify.enabled', 'minify.auto', 'browsercache.enabled', 'dbcache.enabled', 'objectcache.enabled', 'cdn.enabled', 'lazyload.enabled', 'pgcache.cache.home', 'pgcache.cache.feed', 'pgcache.reject.logged'];
        $o = []; foreach (array_unique(array_merge($keys, array_keys($set))) as $k) $o[$k] = $c->get($k);
        return ['plugin' => 'W3 Total Cache', 'settings' => $filter($o), 'note' => 'Any W3TC config key can be read/set by name.'];
      }
      scmcp_fail('Unknown plugin. For other cache plugins use option_search + option_update.');
    }]);

  // ── Jetpack ──
  scmcp_tool(['name' => 'jetpack_modules', 'title' => 'Jetpack modules', 'cap' => 'manage_options', 'mode' => 'write', 'when' => function () { return class_exists('Jetpack'); },
    'desc' => 'List Jetpack modules (stats, related posts, sitemaps, CDN/photon, lazy images, protect, sharing, subscriptions…) with on/off status, or turn modules on/off: activate=[slugs], deactivate=[slugs].',
    'props' => ['activate' => ['type' => 'array', 'items' => ['type' => 'string']], 'deactivate' => ['type' => 'array', 'items' => ['type' => 'string']]],
    'run' => function ($a) {
      foreach (scmcp_list(scmcp_arg($a, 'activate', [])) as $m) Jetpack::activate_module($m, false, false);
      foreach (scmcp_list(scmcp_arg($a, 'deactivate', [])) as $m) Jetpack::deactivate_module($m);
      $active = Jetpack::get_active_modules(); $o = [];
      foreach (Jetpack::get_available_modules() as $slug) { $m = Jetpack::get_module($slug); $o[] = ['slug' => $slug, 'name' => $m['name'] ?? $slug, 'active' => in_array($slug, $active, true), 'description' => $m['description'] ?? '']; }
      return ['connected' => method_exists('Jetpack', 'is_connection_ready') ? Jetpack::is_connection_ready() : null, 'modules' => $o];
    }]);

  // ── WooCommerce ──
  $woo = function () { return class_exists('WooCommerce'); };
  scmcp_tool(['name' => 'woo_products', 'title' => 'WooCommerce products', 'cap' => 'edit_products', 'when' => $woo,
    'desc' => 'List/search WooCommerce products with price, sale price, stock, SKU, status and categories. Filter by stock_status (instock, outofstock, onbackorder) or category slug.',
    'props' => ['search' => ['type' => 'string'], 'category' => ['type' => 'string'], 'stock_status' => ['type' => 'string'], 'status' => ['type' => 'string'], 'per_page' => ['type' => 'integer'], 'page' => ['type' => 'integer']],
    'run' => function ($a) {
      $q = ['limit' => scmcp_per_page($a, 30), 'page' => max(1, scmcp_int($a, 'page', 1)), 'status' => scmcp_arg($a, 'status', ['publish', 'draft', 'pending', 'private']), 'orderby' => 'date', 'order' => 'DESC'];
      if (!empty($a['search'])) $q['s'] = $a['search']; if (!empty($a['category'])) $q['category'] = [$a['category']]; if (!empty($a['stock_status'])) $q['stock_status'] = $a['stock_status'];
      return array_map(function ($p) { return ['id' => $p->get_id(), 'name' => $p->get_name(), 'type' => $p->get_type(), 'status' => $p->get_status(), 'sku' => $p->get_sku(), 'price' => $p->get_price(), 'regular_price' => $p->get_regular_price(), 'sale_price' => $p->get_sale_price(), 'stock_status' => $p->get_stock_status(), 'stock_quantity' => $p->get_stock_quantity(), 'categories' => wp_get_post_terms($p->get_id(), 'product_cat', ['fields' => 'names']), 'link' => $p->get_permalink(), 'total_sales' => $p->get_total_sales()]; }, wc_get_products($q));
    }]);

  scmcp_tool(['name' => 'woo_product_update', 'title' => 'Update a WooCommerce product', 'cap' => 'edit_products', 'mode' => 'write', 'when' => $woo, 'req' => ['id'],
    'desc' => 'Change a product: name, regular_price, sale_price (empty string removes the sale), stock_quantity, stock_status, sku, status, short_description, description. For variations, use the variation ID. To create products use rest_request POST /wc/v3/products.',
    'props' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'regular_price' => ['type' => 'string'], 'sale_price' => ['type' => 'string'], 'stock_quantity' => ['type' => 'integer'], 'stock_status' => ['type' => 'string', 'enum' => ['instock', 'outofstock', 'onbackorder']],
                'sku' => ['type' => 'string'], 'status' => ['type' => 'string'], 'short_description' => ['type' => 'string'], 'description' => ['type' => 'string']],
    'run' => function ($a) {
      $p = wc_get_product((int)$a['id']); if (!$p) scmcp_fail('Product not found');
      foreach (['name', 'regular_price', 'sale_price', 'sku', 'status', 'short_description', 'description', 'stock_status'] as $f) if (array_key_exists($f, $a)) $p->{'set_' . $f}($a[$f]);
      if (array_key_exists('stock_quantity', $a)) { $p->set_manage_stock(true); $p->set_stock_quantity((int)$a['stock_quantity']); }
      $p->save();
      return ['id' => $p->get_id(), 'name' => $p->get_name(), 'price' => $p->get_price(), 'regular_price' => $p->get_regular_price(), 'sale_price' => $p->get_sale_price(), 'stock' => $p->get_stock_quantity(), 'stock_status' => $p->get_stock_status()];
    }]);

  scmcp_tool(['name' => 'woo_orders', 'title' => 'WooCommerce orders', 'cap' => 'edit_shop_orders', 'when' => $woo,
    'desc' => 'List recent orders (filter by status: pending, processing, on-hold, completed, cancelled, refunded, failed) with totals, customer and items.',
    'props' => ['status' => ['type' => 'string'], 'search' => ['type' => 'string', 'description' => 'Customer email or name'], 'days' => ['type' => 'integer', 'description' => 'Only the last N days'], 'per_page' => ['type' => 'integer']],
    'run' => function ($a) {
      $q = ['limit' => scmcp_per_page($a, 25), 'orderby' => 'date', 'order' => 'DESC'];
      if (!empty($a['status'])) $q['status'] = 'wc-' . preg_replace('/^wc-/', '', $a['status']);
      if (!empty($a['days'])) $q['date_created'] = '>' . (time() - DAY_IN_SECONDS * (int)$a['days']);
      if (!empty($a['search'])) $q['billing_email'] = $a['search'];
      return array_map(function ($o) { return ['id' => $o->get_id(), 'number' => $o->get_order_number(), 'status' => $o->get_status(), 'date' => $o->get_date_created() ? $o->get_date_created()->date('Y-m-d H:i') : '', 'total' => $o->get_total(), 'currency' => $o->get_currency(), 'customer' => trim($o->get_billing_first_name() . ' ' . $o->get_billing_last_name()), 'email' => $o->get_billing_email(), 'items' => array_values(array_map(function ($i) { return $i->get_quantity() . ' × ' . $i->get_name(); }, $o->get_items())), 'payment' => $o->get_payment_method_title()]; }, wc_get_orders($q));
    }]);

  scmcp_tool(['name' => 'woo_order_update', 'title' => 'Update a WooCommerce order', 'cap' => 'edit_shop_orders', 'mode' => 'danger', 'when' => $woo, 'req' => ['id'],
    'desc' => 'Change an order\'s status (e.g. completed, processing, cancelled — customers may get an email) and/or add a note (customer_note=true sends it to the customer). Refunds: use the WooCommerce dashboard.',
    'props' => ['id' => ['type' => 'integer'], 'status' => ['type' => 'string'], 'note' => ['type' => 'string'], 'customer_note' => ['type' => 'boolean']],
    'run' => function ($a) {
      $o = wc_get_order((int)$a['id']); if (!$o) scmcp_fail('Order not found');
      if (!empty($a['status'])) $o->update_status(preg_replace('/^wc-/', '', $a['status']), 'Changed via SiteChat MCP. ');
      if (!empty($a['note'])) $o->add_order_note($a['note'], scmcp_bool($a, 'customer_note') ? 1 : 0, true);
      return ['id' => $o->get_id(), 'status' => $o->get_status()];
    }]);

  scmcp_tool(['name' => 'woo_sales', 'title' => 'WooCommerce sales summary', 'cap' => 'view_woocommerce_reports', 'when' => $woo,
    'desc' => 'Sales totals for the last N days (default 30): orders, revenue, average order, top products.',
    'props' => ['days' => ['type' => 'integer']],
    'run' => function ($a) {
      $days = max(1, scmcp_int($a, 'days', 30));
      $orders = wc_get_orders(['limit' => -1, 'status' => ['wc-completed', 'wc-processing', 'wc-on-hold'], 'date_created' => '>' . (time() - DAY_IN_SECONDS * $days), 'return' => 'objects']);
      $rev = 0; $top = [];
      foreach ($orders as $o) { $rev += (float)$o->get_total(); foreach ($o->get_items() as $i) { $n = $i->get_name(); $top[$n] = ($top[$n] ?? 0) + $i->get_quantity(); } }
      arsort($top);
      return ['days' => $days, 'orders' => count($orders), 'revenue' => round($rev, 2), 'currency' => get_woocommerce_currency(), 'average_order' => count($orders) ? round($rev / count($orders), 2) : 0, 'top_products' => array_slice($top, 0, 10, true)];
    }]);

  // ── Any REST API route (covers every plugin that has a REST API) ──
  scmcp_tool(['name' => 'rest_routes', 'title' => 'List REST API routes', 'cap' => 'manage_options', 'gate' => 'allow_rest',
    'desc' => 'List the REST API routes available on this site (WordPress core, WooCommerce wc/v3, Yoast, Rank Math, Jetpack, Elementor, forms, ACF, etc.). Filter by namespace or text, then call them with rest_get / rest_request.',
    'props' => ['filter' => ['type' => 'string', 'description' => 'e.g. "wc/v3", "jetpack", "rankmath", "yoast", "contact-form-7"']],
    'run' => function ($a) {
      $routes = rest_get_server()->get_routes(); $f = (string)scmcp_arg($a, 'filter', ''); $o = [];
      if ($f === '') return ['namespaces' => rest_get_server()->get_namespaces(), 'hint' => 'Pass filter=<namespace> to see its routes'];
      foreach ($routes as $r => $handlers) { if (stripos($r, $f) === false || strpos($r, 'sitechat/') !== false) continue; $m = []; foreach ($handlers as $h) $m = array_merge($m, array_keys(array_filter((array)$h['methods']))); $o[] = ['route' => $r, 'methods' => array_values(array_unique($m))]; }
      return array_slice($o, 0, 300);
    }]);

  $rest = function ($method, $a) {
    $route = '/' . ltrim((string)$a['route'], '/');
    if (strpos($route, '/sitechat/') === 0) scmcp_fail('Not allowed');
    $r = new WP_REST_Request($method, $route);
    $params = (array)scmcp_arg($a, 'params', []);
    if ($method === 'GET' || $method === 'DELETE') $r->set_query_params($params);
    else { $r->set_header('content-type', 'application/json'); $r->set_body(wp_json_encode((object)$params)); $r->set_body_params($params); }
    $res = rest_do_request($r);
    $data = rest_get_server()->response_to_data($res, false);
    $out = ['status' => $res->get_status(), 'data' => $data];
    $h = $res->get_headers(); if (isset($h['X-WP-Total'])) { $out['total'] = (int)$h['X-WP-Total']; $out['total_pages'] = (int)($h['X-WP-TotalPages'] ?? 1); }
    return $out;
  };
  scmcp_tool(['name' => 'rest_get', 'title' => 'Read from any REST API', 'cap' => 'manage_options', 'gate' => 'allow_rest', 'req' => ['route'],
    'desc' => 'GET any REST route on this site as the connected user, e.g. route=/wc/v3/products/coupons, /wp/v2/block-types, /jetpack/v4/module/all, /rankmath/v1/…, /contact-form-7/v1/contact-forms. params = query parameters.',
    'props' => ['route' => ['type' => 'string'], 'params' => ['type' => 'object']],
    'run' => function ($a) use ($rest) { return $rest('GET', $a); }]);
  scmcp_tool(['name' => 'rest_request', 'title' => 'Write to any REST API', 'cap' => 'manage_options', 'gate' => 'allow_rest', 'mode' => 'write', 'req' => ['method', 'route'],
    'desc' => 'POST/PUT/PATCH/DELETE any REST route as the connected user — e.g. create a WooCommerce product (POST /wc/v3/products), coupon, update a Jetpack setting, edit block-theme templates (/wp/v2/templates), navigation (/wp/v2/navigation), widgets (/wp/v2/widgets), global styles. params = JSON body (or query for DELETE). DELETE needs confirm=true after the user agrees.',
    'props' => ['method' => ['type' => 'string', 'enum' => ['POST', 'PUT', 'PATCH', 'DELETE']], 'route' => ['type' => 'string'], 'params' => ['type' => 'object'], 'confirm' => ['type' => 'boolean', 'description' => 'Required for DELETE after the user confirms']],
    'run' => function ($a) use ($rest) { $m = strtoupper($a['method']); if ($m === 'DELETE') scmcp_require_confirm($a, 'delete something through the REST API (' . $a['route'] . ')'); return $rest($m, $a); }]);
});
