<?php
if (!defined('ABSPATH')) exit;

/**
 * Connection keys: the "copy & paste" way to connect.
 *
 * An administrator creates a key in Settings → SiteChat MCP → Connection keys. One key gives
 * three ways to connect:
 *  - Connection key  → paste into the SiteChat plugin for Claude (manages many sites at once)
 *  - ChatGPT app URL → paste into ChatGPT Developer mode (no sign-in needed)
 *  - API key         → paste into a Custom GPT Action (Authentication: API key, Bearer)
 *
 * Keys are stored only as SHA-256 hashes in the tokens table (type "apikey"). Each key acts as the admin
 * who created it, can be revoked any time, and stops working if that user loses admin rights.
 */

define('SCMCP_KEY_PREFIX', 'scmk');

/** Create a key. Returns the plain key (only time it's ever available). */
function scmcp_create_key($label, $user_id, array $controls = [], $days = 0) {
  global $wpdb;
  $label = sanitize_text_field($label) ?: 'AI connection';
  $plain = SCMCP_KEY_PREFIX . wp_generate_password(44, false, false); // 48 chars, letters+digits only
  $client = 'key_' . strtolower(wp_generate_password(16, false, false));
  $now = current_time('mysql', true);
  $wpdb->insert($wpdb->prefix . 'scmcp_clients', ['client_id' => $client, 'client_secret_hash' => '', 'name' => $label, 'redirect_uris' => '', 'created' => $now]);
  $wpdb->insert($wpdb->prefix . 'scmcp_tokens', [
    'token_hash' => hash('sha256', $plain), 'type' => 'apikey', 'client_id' => $client,
    'user_id' => (int)$user_id, 'expires' => $days > 0 ? time() + (int)$days * DAY_IN_SECONDS : 4102444800, 'created' => $now, // no expiry unless chosen
  ]);
  if ($controls) scmcp_client_meta_save($client, $controls);
  return $plain;
}

/** Find an active key row (or null). */
function scmcp_find_key($plain) {
  if (strpos((string)$plain, SCMCP_KEY_PREFIX) !== 0 || strlen($plain) < 40) return null;
  return scmcp_find_token($plain, 'apikey');
}

/** The one-line connection key the Claude plugin understands: sitechat_<base64url(json)> */
function scmcp_connection_string($plain) {
  $payload = wp_json_encode(['v' => 1, 'name' => get_bloginfo('name'), 'site' => home_url('/'), 'url' => scmcp_mcp_url(), 'key' => $plain], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  return 'sitechat_' . rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
}

/** Authenticate a key; returns user id or 0. Also records last use and the app name for the log. */
function scmcp_auth_key($plain) {
  $row = scmcp_find_key($plain);
  if (!$row) return 0;
  global $wpdb;
  $u = get_userdata($row->user_id);
  if (!$u || !user_can($u, scmcp_setting('approve_cap', 'manage_options'))) return 0;
  $name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}scmcp_clients WHERE client_id=%s", $row->client_id));
  $GLOBALS['scmcp_client_name'] = 'Key: ' . ($name ?: $row->client_id);
  if (!scmcp_client_gate($row->client_id)) return 0;
  $wpdb->update($wpdb->prefix . 'scmcp_tokens', ['last_used' => current_time('mysql', true)], ['id' => $row->id]);
  return (int)$row->user_id;
}

/* ---------------------------------------------------------------------------
 * ChatGPT Custom GPT "Actions" — a small REST API + OpenAPI schema.
 * GPT Actions can't speak MCP, so they call these two endpoints instead:
 *   GET  /wp-json/sitechat/v1/actions/tools   → list available tools
 *   POST /wp-json/sitechat/v1/actions/call    → run one tool {tool, arguments}
 * Schema (import into the GPT editor): /wp-json/sitechat/v1/openapi.json
 * ------------------------------------------------------------------------- */
add_action('rest_api_init', function () {
  register_rest_route(SCMCP_NS, '/openapi.json', ['methods' => 'GET', 'callback' => 'scmcp_openapi', 'permission_callback' => '__return_true']);
  register_rest_route(SCMCP_NS, '/actions/tools', ['methods' => 'GET', 'callback' => 'scmcp_action_tools', 'permission_callback' => '__return_true']);
  register_rest_route(SCMCP_NS, '/actions/call', ['methods' => 'POST', 'callback' => 'scmcp_action_call', 'permission_callback' => '__return_true']);
  register_rest_route(SCMCP_NS, '/actions/upload', ['methods' => 'POST', 'callback' => 'scmcp_action_upload', 'permission_callback' => '__return_true']);
});

function scmcp_action_auth() {
  if (!scmcp_setting('enabled')) return new WP_REST_Response(['error' => 'SiteChat MCP is turned off in Settings.'], 503);
  $t = scmcp_bearer_token();
  $uid = $t ? scmcp_auth_key($t) : 0;
  if (!$uid && $t && ($row = scmcp_find_token($t, 'access'))) { $u = get_userdata($row->user_id); if ($u && user_can($u, scmcp_setting('approve_cap', 'manage_options')) && scmcp_client_gate($row->client_id)) { $uid = (int)$row->user_id; $GLOBALS['scmcp_client_name'] = 'OAuth app'; } }
  if (!$uid && $t) scmcp_log_auth_failure();
  if (!$uid) return new WP_REST_Response(['error' => 'Missing or invalid API key. In the GPT editor set Authentication → API Key → Bearer and paste the key from Settings → SiteChat MCP → Connection keys.'], 401);
  wp_set_current_user($uid);
  return $uid;
}

function scmcp_action_tools(WP_REST_Request $req) {
  $a = scmcp_action_auth(); if ($a instanceof WP_REST_Response) return $a;
  $out = [];
  $full = $req->get_param('tool');
  foreach (scmcp_tools_list() as $t) {
    if ($full && $t['name'] !== $full) continue;
    $props = (array)($t['inputSchema']['properties'] ?? []);
    $out[] = $full
      ? ['name' => $t['name'], 'description' => $t['description'], 'destructive' => !empty($t['annotations']['destructiveHint']), 'inputSchema' => $t['inputSchema']]
      : ['name' => $t['name'], 'description' => scmcp_shorten($t['description'], 160), 'args' => implode(', ', array_map(function ($k) use ($t) { return $k . (in_array($k, (array)($t['inputSchema']['required'] ?? []), true) ? '*' : ''); }, array_keys($props))), 'readOnly' => !empty($t['annotations']['readOnlyHint'])];
  }
  return new WP_REST_Response(['site' => get_bloginfo('name'), 'url' => home_url('/'), 'note' => 'args marked * are required. Call GET /actions/tools?tool=NAME for the full argument schema. Destructive tools need "confirm": true — ask the user first.', 'tools' => $out], 200);
}

function scmcp_action_call(WP_REST_Request $req) {
  $a = scmcp_action_auth(); if ($a instanceof WP_REST_Response) return $a;
  if (function_exists('set_time_limit')) @set_time_limit(300);
  $body = json_decode($req->get_body(), true);
  if (!is_array($body)) $body = $req->get_params();
  $tool = sanitize_key($body['tool'] ?? '');
  $args = $body['arguments'] ?? [];
  if (is_string($args)) $args = json_decode($args, true) ?: [];
  // Files from the conversation (GPT Actions put them in openaiFileIdRefs): hand them to the tool
  $refs = scmcp_action_file_refs($body);
  if ($refs && is_array($args)) {
    if ($tool === 'publish_article') $args['image_files'] = array_merge((array)($args['image_files'] ?? []), $refs);
    elseif ($tool === 'media_upload' && count($refs) === 1 && empty($args['url']) && empty($args['upload_id']) && empty($args['base64']) && empty($args['media_id'])) $args['file'] = $refs[0];
  }
  if (!$tool) return new WP_REST_Response(['ok' => false, 'error' => 'Send {"tool": "tool_name", "arguments": {...}}'], 400);
  $res = scmcp_call_tool($tool, is_array($args) ? $args : []);
  $text = $res['content'][0]['text'] ?? '';
  if (strlen($text) > 90000) $text = substr($text, 0, 90000) . "\n… (truncated for ChatGPT; narrow the request with per_page/filters)";
  $data = json_decode($text, true);
  return new WP_REST_Response(['ok' => empty($res['isError']), 'tool' => $tool, 'result' => $data === null ? $text : $data], 200);
}

function scmcp_openapi() {
  $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower(wp_parse_url(home_url(), PHP_URL_HOST) ?: 'site'));
  $slug = trim(preg_replace('/^www_/', '', $slug), '_');
  $name = get_bloginfo('name') ?: $slug;
  $spec = [
    'openapi' => '3.1.0',
    'info' => ['title' => $name . ' — WordPress control (SiteChat)', 'version' => SCMCP_VERSION, 'description' => 'Manage the WordPress site ' . home_url('/') . ': posts, pages, media, SEO, plugins, themes, cache, users, settings, WooCommerce and more.'],
    'servers' => [['url' => untrailingslashit(rest_url(SCMCP_NS))]],
    'paths' => [
      '/actions/tools' => ['get' => [
        'operationId' => $slug . '_listTools',
        'summary' => 'List the tools available on ' . $name,
        'description' => 'Returns every tool with a short description and its arguments (* = required). Pass tool=NAME to get one tool\'s full argument schema. Call this first.',
        'parameters' => [['name' => 'tool', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Optional tool name to get its full schema']],
        'responses' => ['200' => ['description' => 'Tool list', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
      ]],
      '/actions/call' => ['post' => [
        'operationId' => $slug . '_runTool',
        'summary' => 'Run a tool on ' . $name,
        'description' => 'Runs one tool. Destructive tools (delete, update, install, settings) require arguments.confirm=true — only after the user said yes.',
        'x-openai-isConsequential' => true,
        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
          'type' => 'object', 'required' => ['tool'],
          'properties' => [
            'tool' => ['type' => 'string', 'description' => 'Tool name from listTools, e.g. posts_list, seo_update, cache_purge'],
            'arguments' => ['type' => 'object', 'description' => 'Tool arguments as an object', 'additionalProperties' => true],
            'openaiFileIdRefs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Images from this conversation (uploaded or generated) for publish_article (become image_files, refer to them with images[].file_index) or media_upload (one file). Up to 10.'],
          ],
        ]]]],
        'responses' => ['200' => ['description' => 'Tool result', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
      ]],
      '/actions/upload' => ['post' => [
        'operationId' => $slug . '_uploadImages',
        'summary' => 'Upload images from this conversation to ' . $name,
        'description' => 'Sends images from the conversation (uploaded by the user or generated by ChatGPT) to the WordPress media library, converted to WebP when smaller. Optional: attach to post_id, make the first one featured (set_featured), insert into the post (insert_position: end, start, after_paragraph:N, after_heading:N). Returns media ids and URLs.',
        'x-openai-isConsequential' => true,
        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
          'type' => 'object', 'required' => ['openaiFileIdRefs'],
          'properties' => [
            'openaiFileIdRefs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The image file(s) from the conversation (up to 10)'],
            'alt' => ['type' => 'string'], 'title' => ['type' => 'string'], 'caption' => ['type' => 'string'], 'description' => ['type' => 'string'],
            'filename' => ['type' => 'string', 'description' => 'SEO file name without extension'],
            'post_id' => ['type' => 'integer'], 'set_featured' => ['type' => 'boolean'], 'insert_position' => ['type' => 'string'],
          ],
        ]]]],
        'responses' => ['200' => ['description' => 'Upload results', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
      ]],
    ],
    'components' => ['schemas' => new stdClass(), 'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']]],
    'security' => [['bearerAuth' => []]],
  ];
  $r = new WP_REST_Response($spec, 200);
  $r->header('Access-Control-Allow-Origin', '*');
  return $r;
}

/** Ready-to-paste instructions for a Custom GPT. */
function scmcp_gpt_instructions() {
  return "You are the website manager for " . get_bloginfo('name') . " (" . home_url('/') . "), a WordPress site.\n"
    . "- If listTools only shows license_status, or any tool returns an error code starting with license_, the SiteChat MCP license is not active: call license_status and show the user its tell_user message exactly, with the Shop, My Account and License keys links. Do not try other tools.\n"
    . "- Always call listTools first to see what you can do, then runTool with the right tool and arguments. For an unfamiliar tool, call listTools with tool=NAME to get its arguments.\n"
    . "- Start with site_info when you need context about the site.\n"
    . "- Before anything destructive (deleting, updating plugins/themes/core, changing settings, bulk replace, user changes), explain exactly what will change and wait for the user's yes. Only then send \"confirm\": true.\n"
    . "- For search & replace, run it with dry_run first and show the preview.\n"
    . "- Images from this conversation (uploaded or generated): send them as files, never as /mnt/data paths. To publish an article with images in one step use runTool with tool=publish_article, include the images in openaiFileIdRefs and refer to them with images[].file_index; put [[image:KEY]] placeholders on their own line in the content where images go. To only upload, use uploadImages. Public image URLs can go in images[].url. Never invent image URLs.\n"
    . "- After changing content or settings, purge the cache with cache_purge.\n"
    . "- Report what you changed with links to the affected pages.";
}

/** Normalise GPT Actions openaiFileIdRefs (objects at runtime; strings if the model passed bare ids/paths). */
function scmcp_action_file_refs(array $body) {
  $out = [];
  foreach ((array)($body['openaiFileIdRefs'] ?? []) as $r) {
    if (is_string($r)) { $j = json_decode($r, true); $r = is_array($j) ? $j : $r; }
    if (is_array($r) && !empty($r['download_link'])) $out[] = ['download_url' => $r['download_link'], 'file_id' => (string)($r['id'] ?? ''), 'file_name' => (string)($r['name'] ?? ''), 'mime_type' => (string)($r['mime_type'] ?? '')];
    elseif (is_array($r) && !empty($r['download_url'])) $out[] = $r;
    else $out[] = ['path' => is_string($r) ? $r : wp_json_encode($r)]; // will be refused with a clear message
  }
  return $out;
}

/** GPT Actions: upload conversation files (incl. generated images) to the media library. */
function scmcp_action_upload(WP_REST_Request $req) {
  $a = scmcp_action_auth(); if ($a instanceof WP_REST_Response) return $a;
  if (function_exists('set_time_limit')) @set_time_limit(300);
  $body = json_decode($req->get_body(), true); if (!is_array($body)) $body = $req->get_params();
  $refs = scmcp_action_file_refs($body);
  if (!$refs) return new WP_REST_Response(['ok' => false, 'code' => 'no_files', 'error' => 'No files received. Include the image(s) from the conversation in openaiFileIdRefs.'], 400);
  $out = []; $pid = (int)($body['post_id'] ?? 0);
  foreach ($refs as $i => $ref) {
    $args = ['file' => $ref] + array_intersect_key($body, array_flip(['alt', 'title', 'caption', 'description', 'filename', 'post_id']));
    if ($i > 0 && !empty($args['filename'])) $args['filename'] .= '-' . ($i + 1);
    if ($i === 0 && !empty($body['set_featured'])) $args['set_featured'] = true;
    if ($pid && !empty($body['insert_position'])) $args['insert'] = ['position' => (string)$body['insert_position']];
    if (!empty($ref['path'])) { $args = ['url' => $ref['path']] + $args; unset($args['file']); }
    $res = scmcp_call_tool('media_upload', $args);
    $d = json_decode($res['content'][0]['text'] ?? '', true);
    $out[] = ['ok' => empty($res['isError'])] + (is_array($d) ? $d : ['error' => $res['content'][0]['text'] ?? '']);
  }
  return new WP_REST_Response(['ok' => !in_array(false, array_column($out, 'ok'), true), 'uploaded' => count(array_filter(array_column($out, 'ok'))), 'results' => $out], 200);
}
