<?php
if (!defined('ABSPATH')) exit;

/**
 * Tool registry.
 *
 * scmcp_tool([
 *   'name'  => 'posts_list',                // unique, snake_case
 *   'title' => 'List posts',
 *   'desc'  => 'What it does and when to use it (shown to the AI).',
 *   'props' => [ 'search' => ['type'=>'string','description'=>'…'] ],   // JSON Schema properties
 *   'req'   => ['id'],                       // required properties
 *   'mode'  => 'read' | 'write' | 'danger',  // danger = needs confirm:true when confirmations are on
 *   'cap'   => 'edit_posts',                 // WordPress capability the connected user needs
 *   'gate'  => 'allow_extensions',           // optional safety switch from settings
 *   'when'  => callable,                     // optional: only list the tool when this returns true (e.g. plugin active)
 *   'run'   => function(array $args) { return [...]; },
 * ]);
 */
$GLOBALS['scmcp_tools'] = [];

function scmcp_tool(array $t) {
  $t += ['title' => '', 'props' => [], 'req' => [], 'mode' => 'read', 'cap' => 'read', 'gate' => null, 'when' => null, 'module' => null, 'defs' => null, 'meta' => null];
  if (!$t['module']) $t['module'] = scmcp_module_for($t['name']);
  $GLOBALS['scmcp_tools'][$t['name']] = $t;
}

/** Feature groups that can be switched on/off as a whole (Settings → SiteChat MCP → Controls) and granted per connection. */
function scmcp_modules() {
  return [
    'content' => ['Posts, pages & comments', 'Write and edit posts, pages and custom post types, categories, tags, comments, revisions, search & replace, live page checks.'],
    'builders' => ['Page builders', 'Elementor, WPBakery / Visual Composer, Divi, Beaver Builder, Bricks, Oxygen, Avada and block editor layouts, templates, global styles and Additional CSS.'],
    'media' => ['Media library', 'Upload, edit, alt text, delete images and files.'],
    'seo' => ['SEO & redirects', 'Yoast, Rank Math, All in One SEO, SEOPress, The SEO Framework, audits and redirects.'],
    'menus' => ['Menus', 'Navigation menus and menu items.'],
    'cache' => ['Cache & speed', 'Purge and configure WP Rocket, LiteSpeed, W3 Total Cache and other caches.'],
    'plugins' => ['Plugins', 'List, activate, install, update and delete plugins.'],
    'themes' => ['Themes', 'Switch, install, update and delete themes.'],
    'users' => ['Users', 'Create, edit and delete users and roles.'],
    'settings' => ['Site settings & options', 'Core settings and any plugin option.'],
    'maintenance' => ['Maintenance & health', 'Site health, maintenance mode, scheduled tasks, database cleanup, core updates.'],
    'woocommerce' => ['WooCommerce', 'Products, orders and sales reports.'],
    'jetpack' => ['Jetpack', 'Jetpack modules.'],
    'rest' => ['Any REST API', 'Call any plugin\'s REST API (Elementor, forms, WooCommerce…).'],
    'database' => ['Database', 'SQL queries (reads; writes have their own safety switch).'],
    'files' => ['Files', 'Read and edit theme/plugin files (also needs the Files safety switch).'],
    'system' => ['Site overview & activity', 'Site information and the activity log. Recommended on.'],
  ];
}

/** Access levels a connection (app or key) can have. */
function scmcp_levels() {
  return [
    'full' => ['Full access', 'Everything the site\'s Controls and Safety switches allow.'],
    'editor' => ['Content & design', 'Content, page builders, media, SEO, menus and cache only. No plugins, themes, users, settings, database or files.'],
    'readonly' => ['Read-only', 'Can look at everything allowed, change nothing.'],
    'custom' => ['Custom', 'Only the modules you tick.'],
  ];
}
const SCMCP_EDITOR_MODULES = ['content', 'builders', 'media', 'seo', 'menus', 'cache', 'system'];

function scmcp_module_for($name) {
  $map = [
    '/^(builder_)/' => 'builders', '/^(media_)/' => 'media', '/^(seo_|redirects$)/' => 'seo', '/^(menus?_)/' => 'menus', '/^cache_/' => 'cache',
    '/^plugins?_/' => 'plugins', '/^themes?_/' => 'themes', '/^users?_/' => 'users', '/^(settings_|option_)/' => 'settings',
    '/^(maintenance_mode|cron_events|cleanup|site_health|core_update)$/' => 'maintenance', '/^woo_/' => 'woocommerce', '/^jetpack_/' => 'jetpack',
    '/^rest_/' => 'rest', '/^db_/' => 'database', '/^(files|file_write)$/' => 'files', '/^(site_info|activity_log)$/' => 'system',
  ];
  foreach ($map as $re => $m) if (preg_match($re, $name)) return $m;
  return 'content';
}

/** Restrictions of the connection making this request (set during authentication). */
function scmcp_scope() { return $GLOBALS['scmcp_scope'] ?? null; }

function scmcp_all_tools() {
  static $done = false;
  if (!$done) { do_action('scmcp_register_tools'); $done = true; } // extension point for other plugins
  return $GLOBALS['scmcp_tools'];
}

/** Why a tool is unavailable for the current user/settings, or '' if it is available. */
function scmcp_tool_blocked($t) {
  if (in_array($t['name'], (array)scmcp_setting('disabled_tools', []), true)) return 'This tool is turned off in Settings → SiteChat MCP → Controls.';
  $mods = scmcp_modules();
  if (in_array($t['module'], (array)scmcp_setting('disabled_modules', []), true)) return 'The "' . ($mods[$t['module']][0] ?? $t['module']) . '" module is turned off in Settings → SiteChat MCP → Controls.';
  if ($sc = scmcp_scope()) {
    $lvl = $sc['level'] ?? 'full';
    if ($lvl === 'readonly' && $t['mode'] !== 'read') return 'This connection has read-only access. Change it in Settings → SiteChat MCP → Sessions.';
    if ($lvl === 'editor' && !in_array($t['module'], SCMCP_EDITOR_MODULES, true)) return 'This connection has "Content & design" access, which does not include ' . ($mods[$t['module']][0] ?? $t['module']) . '. Change it in Settings → SiteChat MCP → Sessions.';
    if ($lvl === 'custom') {
      if (!in_array($t['module'], (array)($sc['modules'] ?? []), true)) return 'This connection is not allowed to use ' . ($mods[$t['module']][0] ?? $t['module']) . '. Change it in Settings → SiteChat MCP → Sessions.';
      if (!empty($sc['custom_readonly']) && $t['mode'] !== 'read') return 'This connection has read-only access. Change it in Settings → SiteChat MCP → Sessions.';
    }
  }
  if ($t['mode'] !== 'read' && scmcp_setting('read_only')) return 'SiteChat MCP is in read-only mode. Turn it off in Settings → SiteChat MCP to make changes.';
  if ($t['gate'] && !scmcp_setting($t['gate'])) return 'This action is switched off for safety. Enable "' . scmcp_gate_label($t['gate']) . '" in Settings → SiteChat MCP.';
  if ($t['cap'] && !current_user_can($t['cap'])) return 'The connected WordPress user lacks the "' . $t['cap'] . '" capability.';
  if ($t['when'] && !call_user_func($t['when'])) return 'Not available on this site (required plugin is not active).';
  return '';
}

function scmcp_gate_label($g) {
  $l = ['allow_delete' => 'Allow deleting content', 'allow_extensions' => 'Allow installing/updating/deleting plugins & themes', 'allow_core' => 'Allow WordPress core updates',
        'allow_users' => 'Allow managing users', 'allow_options' => 'Allow changing raw options', 'allow_rest' => 'Allow any REST API request', 'allow_sql_read' => 'Allow read-only database queries',
        'allow_sql_write' => 'Allow database write queries', 'allow_files' => 'Allow reading & editing files'];
  return $l[$g] ?? $g;
}

/** tools/list payload. Unavailable tools are hidden so the AI only sees what it can actually use. */
function scmcp_tools_list() {
  $out = [];
  // Without an active license the AI only sees license_status, so it explains the situation instead of trying tools
  $unlicensed = function_exists('scmcp_license_entitled') && !scmcp_license_entitled();
  foreach (scmcp_all_tools() as $t) {
    if ($unlicensed && !in_array($t['name'], scmcp_license_free_tools(), true)) continue;
    if (scmcp_tool_blocked($t) !== '') continue;
    $props = $t['props'];
    $req = $t['req'];
    $danger = $t['mode'] === 'danger' && scmcp_setting('require_confirm');
    if ($danger) {
      $props['confirm'] = ['type' => 'boolean', 'description' => 'Required: set to true ONLY after the user has explicitly confirmed this exact action in the chat.'];
      $req[] = 'confirm';
    }
    $schema = ['type' => 'object', 'properties' => $props ?: new stdClass()];
    if ($req) $schema['required'] = array_values(array_unique($req));
    if (!empty($t['defs'])) $schema['$defs'] = $t['defs'];
    $out[] = [
      'name' => $t['name'],
      'title' => $t['title'] ?: ucfirst(str_replace('_', ' ', $t['name'])),
      'description' => $t['desc'] . ($danger ? ' ⚠️ Destructive or high-impact: describe exactly what will happen and get the user\'s explicit "yes" before calling with confirm=true.' : ''),
      'inputSchema' => $schema,
      'annotations' => [
        'title' => $t['title'] ?: $t['name'],
        'readOnlyHint' => $t['mode'] === 'read',
        'destructiveHint' => $t['mode'] === 'danger',
        'idempotentHint' => $t['mode'] === 'read',
        'openWorldHint' => false,
      ],
    ];
    if (!empty($t['meta'])) $out[count($out) - 1]['_meta'] = $t['meta'];
  }
  return $out;
}

/** Execute a tool with all checks. Returns MCP CallToolResult. */
function scmcp_call_tool($name, $args) {
  $tools = scmcp_all_tools();
  $start = microtime(true);
  $args = is_array($args) ? $args : [];
  if (!isset($tools[$name])) return scmcp_tool_result(['error' => "Unknown tool: $name"], true);
  $t = $tools[$name];
  $GLOBALS['scmcp_log_kind'] = $t['mode'];
  // Commercial license (in addition to — never instead of — WordPress capabilities and SiteChat permissions)
  if (function_exists('scmcp_license_gate') && ($lic = scmcp_license_gate($name))) { scmcp_log($name, $args, false, $lic['error'], $start, 'license'); return scmcp_tool_result($lic, true); }
  $blocked = scmcp_tool_blocked($t);
  if ($blocked) { scmcp_log($name, $args, false, $blocked, $start, 'blocked'); return scmcp_tool_result(['error' => $blocked], true); }
  if ($limited = scmcp_rate_limited()) { scmcp_log($name, $args, false, $limited, $start, 'rate_limited'); return scmcp_tool_result(['error' => $limited], true); }
  foreach ($t['req'] as $r) if (!array_key_exists($r, $args) || $args[$r] === '' || $args[$r] === null) return scmcp_tool_result(['error' => "Missing required argument: $r"], true);
  if ($t['mode'] === 'danger' && scmcp_setting('require_confirm') && !scmcp_bool($args, 'confirm')) {
    scmcp_log($name, $args, false, 'Waiting for the user to confirm', $start, 'confirm');
    return scmcp_tool_result(['error' => 'Confirmation required. Explain to the user exactly what this will do, ask them to confirm, then call again with confirm=true.'], true);
  }
  $args['__confirmed'] = scmcp_bool($args, 'confirm');
  unset($args['confirm']);
  $GLOBALS['scmcp_running_tool'] = $name;
  try {
    $res = call_user_func($t['run'], $args);
    scmcp_log($name, $args, true, '', $start);
    if ($t['mode'] === 'danger' || ($args['__confirmed'] && $t['mode'] !== 'read')) scmcp_notify('destructive', $name, $args);
    return scmcp_tool_result($res, false);
  } catch (SCMCP_Error $e) {
    $confirm = strpos($e->getMessage(), 'Confirmation required') === 0;
    scmcp_log($name, $args, false, $e->getMessage() . ($e->error_code ? ' [' . $e->error_code . ']' : ''), $start, $confirm ? 'confirm' : 'error');
    return scmcp_tool_result($e->payload(), true);
  } catch (Throwable $e) {
    scmcp_log($name, $args, false, 'PHP error: ' . $e->getMessage(), $start);
    return scmcp_tool_result(['error' => 'The tool failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'], true);
  }
}

/** For tools where only some options are destructive: call inside run(). */
function scmcp_require_confirm(array $a, $what) {
  if (scmcp_setting('require_confirm') && empty($a['__confirmed'])) scmcp_fail("Confirmation required: this will $what. Tell the user exactly what will change, ask them to confirm, then call again with confirm=true.");
}

function scmcp_tool_result($data, $isError) {
  $text = is_string($data) ? $data : wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  if (strlen($text) > 200000) $text = substr($text, 0, 200000) . "\n… (truncated: result was " . strlen($text) . ' bytes; use filters, per_page or fields to narrow it)';
  return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => (bool)$isError];
}

function scmcp_log($tool, $args, $ok, $msg, $start, $status = null) {
  global $wpdb;
  if (is_array($args)) unset($args['__confirmed']);
  $wpdb->insert($wpdb->prefix . 'scmcp_log', [
    'ts' => current_time('mysql', true), 'user_id' => get_current_user_id(), 'client' => substr((string)($GLOBALS['scmcp_client_name'] ?? ''), 0, 190),
    'client_id' => substr((string)($GLOBALS['scmcp_client_id'] ?? ''), 0, 64), 'session' => substr((string)($GLOBALS['scmcp_session'] ?? ''), 0, 64),
    'kind' => substr((string)($GLOBALS['scmcp_log_kind'] ?? ''), 0, 10), 'status' => $status ?: ($ok ? 'ok' : 'error'),
    'tool' => substr($tool, 0, 100), 'args' => wp_json_encode(scmcp_shorten($args)), 'ok' => $ok ? 1 : 0, 'message' => substr((string)$msg, 0, 2000),
    'ip' => scmcp_ip(), 'ms' => (int)round((microtime(true) - $start) * 1000),
  ]);
}

/** Per-connection rate limit (calls per minute). Returns an error message or ''. */
function scmcp_rate_limited() {
  $max = (int)scmcp_setting('rate_limit', 120);
  if ($max <= 0) return '';
  $k = 'scmcp_rl_' . md5(($GLOBALS['scmcp_client_id'] ?? scmcp_ip()) . '|' . gmdate('YmdHi'));
  $n = (int)get_transient($k) + 1;
  set_transient($k, $n, 120);
  return $n > $max ? "Rate limit reached ($max actions per minute for this connection). Wait a minute and continue; the site owner can change the limit in Settings → SiteChat MCP → Controls." : '';
}

/** Email alerts (Settings → SiteChat MCP → Controls). $event: destructive | new_app | failed_auth */
function scmcp_notify($event, $what, $details = []) {
  $to = (string)scmcp_setting('notify_email', '');
  if (!$to || !is_email($to) || !scmcp_setting('notify_' . $event)) return;
  if ($event === 'failed_auth') { $k = 'scmcp_nf_' . md5(scmcp_ip()); if (get_transient($k)) return; set_transient($k, 1, HOUR_IN_SECONDS); }
  $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
  $subj = ['destructive' => "[$site] AI action: $what", 'new_app' => "[$site] New AI connection: $what", 'failed_auth' => "[$site] Rejected AI connection attempt"][$event] ?? "[$site] SiteChat";
  $body = "Site: " . home_url('/') . "\nTime (UTC): " . gmdate('Y-m-d H:i:s') . "\nConnection: " . ($GLOBALS['scmcp_client_name'] ?? '-') . "\nUser: " . (wp_get_current_user()->user_login ?? '-') . "\nIP: " . scmcp_ip() . "\n\n";
  $body .= ($event === 'destructive' ? "Tool: $what\nDetails: " . wp_json_encode(scmcp_shorten($details), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : (string)$what) . "\n\nSessions & activity: " . admin_url('options-general.php?page=sitechat-mcp&tab=sessions');
  wp_mail($to, $subj, $body);
}

/**
 * If PHP dies with a fatal error while a tool runs (typically: memory exhausted on a huge image),
 * WordPress would answer with an HTML/JSON 500 page and the AI only sees "internal error".
 * During MCP requests we answer with a proper JSON-RPC tool error that says what happened.
 */
add_filter('wp_die_json_handler', function ($h) { return !empty($GLOBALS['scmcp_running_tool']) ? 'scmcp_fatal_json_handler' : $h; }, 99);
add_filter('wp_die_handler', function ($h) { return !empty($GLOBALS['scmcp_running_tool']) ? 'scmcp_fatal_json_handler' : $h; }, 99);
function scmcp_fatal_json_handler($message, $title = '', $args = []) {
  $err = error_get_last();
  $raw = $err ? $err['message'] : (is_wp_error($message) ? $message->get_error_message() : wp_strip_all_tags((string)$message));
  $tool = $GLOBALS['scmcp_running_tool'];
  $text = stripos($raw, 'Allowed memory size') !== false
    ? 'The server ran out of memory while running ' . $tool . ' (PHP memory_limit ' . ini_get('memory_limit') . '). For images: use a smaller file (under ~4000 px), or ask the host to raise WP_MEMORY_LIMIT.'
    : (stripos($raw, 'Maximum execution time') !== false ? 'The server stopped ' . $tool . ' because it took too long (max_execution_time ' . ini_get('max_execution_time') . 's). Try fewer or smaller items per call.' : 'The server hit a PHP error while running ' . $tool . ': ' . substr($raw, 0, 500));
  if (function_exists('scmcp_log')) { try { scmcp_log($tool, [], false, $text, microtime(true), 'error'); } catch (Throwable $e) {} }
  while (ob_get_level()) ob_end_clean();
  if (!headers_sent()) { status_header(200); header('Content-Type: application/json; charset=utf-8'); }
  echo wp_json_encode(['jsonrpc' => '2.0', 'id' => $GLOBALS['scmcp_rpc_id'] ?? null, 'result' => ['content' => [['type' => 'text', 'text' => wp_json_encode(['error' => $text, 'code' => 'server_fatal'])]], 'isError' => true]]);
  exit;
}
