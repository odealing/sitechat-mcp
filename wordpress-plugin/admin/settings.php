<?php
if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
  add_options_page('SiteChat MCP', 'SiteChat MCP', 'manage_options', 'sitechat-mcp', 'scmcp_settings_page');
});

function scmcp_admin_url($args = []) { return add_query_arg(array_merge(['page' => 'sitechat-mcp'], $args), admin_url('options-general.php')); }
function scmcp_admin_back($args) { wp_safe_redirect(scmcp_admin_url($args)); exit; }
function scmcp_admin_guard($nonce) { if (!current_user_can('manage_options')) wp_die('No'); check_admin_referer($nonce); }
/** Feature settings need an active license (revoking/pausing connections never does). */
function scmcp_admin_require_license() {
  if (function_exists('scmcp_license_entitled') && !scmcp_license_entitled()) {
    set_transient('scmcp_license_notice_' . get_current_user_id(), ['ok' => false, 'message' => __('SiteChat MCP settings are locked until the license is active. Activate or renew it below.', 'sitechat-mcp')], 120);
    wp_safe_redirect(admin_url('options-general.php?page=sitechat-mcp&tab=license')); exit;
  }
}

/* ============================================================ save handlers */

add_action('admin_post_scmcp_save', function () {
  scmcp_admin_guard('scmcp_save');
  scmcp_admin_require_license();
  $s = scmcp_settings(); $in = wp_unslash($_POST);
  $tab = sanitize_key($in['tab'] ?? 'settings');
  if ($tab === 'settings') {
    foreach (['enabled', 'read_only', 'allow_delete', 'allow_extensions', 'allow_core', 'allow_users', 'allow_options', 'allow_rest', 'allow_sql_read', 'allow_sql_write', 'allow_files', 'require_confirm'] as $k) $s[$k] = !empty($in[$k]);
    $s['approve_cap'] = in_array($in['approve_cap'] ?? '', ['manage_options', 'edit_others_posts', 'publish_posts'], true) ? $in['approve_cap'] : 'manage_options';
    $s['log_days'] = max(1, min(3650, (int)($in['log_days'] ?? 90)));
  }
  if ($tab === 'controls') {
    $mods = array_map('sanitize_key', (array)($in['modules'] ?? []));
    $s['disabled_modules'] = array_values(array_diff(array_keys(scmcp_modules()), $mods));
    $enabled = array_map('sanitize_key', (array)($in['tools'] ?? []));
    $s['disabled_tools'] = array_values(array_diff(array_keys(scmcp_all_tools()), $enabled));
    $s['rate_limit'] = max(0, min(10000, (int)($in['rate_limit'] ?? 120)));
    $s['notify_email'] = sanitize_email($in['notify_email'] ?? '');
    foreach (['notify_destructive', 'notify_new_app', 'notify_failed_auth'] as $k) $s[$k] = !empty($in[$k]);
    $s['media_webp'] = !empty($in['media_webp']);
    $s['media_quality'] = max(40, min(100, (int)($in['media_quality'] ?? 82)));
    $s['media_max_dim'] = max(0, min(10000, (int)($in['media_max_dim'] ?? 2560)));
    $s['media_max_mb'] = max(1, min(512, (int)($in['media_max_mb'] ?? 20)));
    $s['media_base64_max_mb'] = max(1, min(50, (int)($in['media_base64_max_mb'] ?? 8)));
    $s['upload_ttl'] = max(60, min(86400, (int)($in['upload_ttl'] ?? 15) * 60));
  }
  if ($tab === 'secret') {
    if (!empty($in['regenerate']) || empty($s['secret_key'])) $s['secret_key'] = wp_generate_password(48, false, false);
    $s['secret_enabled'] = !empty($in['secret_enabled']);
    $s['secret_user'] = get_current_user_id();
  }
  update_option('scmcp_settings', $s, false);
  scmcp_admin_back(['tab' => $tab, 'saved' => 1]);
});

function scmcp_controls_from_post(array $in) {
  $level = array_key_exists($in['level'] ?? '', scmcp_levels()) ? $in['level'] : 'full';
  return [
    'level' => $level,
    'modules' => array_values(array_intersect(array_map('sanitize_key', (array)($in['mods'] ?? [])), array_keys(scmcp_modules()))),
    'custom_readonly' => !empty($in['custom_readonly']),
    'ips' => sanitize_text_field($in['ips'] ?? ''),
    'note' => sanitize_text_field($in['note'] ?? ''),
  ];
}

add_action('admin_post_scmcp_newkey', function () {
  scmcp_admin_guard('scmcp_newkey');
  scmcp_admin_require_license();
  $in = wp_unslash($_POST);
  $plain = scmcp_create_key($in['label'] ?? '', get_current_user_id(), scmcp_controls_from_post($in), max(0, (int)($in['days'] ?? 0)));
  set_transient('scmcp_newkey_' . get_current_user_id(), $plain, 900);
  scmcp_admin_back(['tab' => 'keys', 'new' => 1]);
});

add_action('admin_post_scmcp_session', function () {
  scmcp_admin_guard('scmcp_session');
  $in = wp_unslash($_POST);
  $cid = sanitize_text_field($in['client_id'] ?? '');
  $do = sanitize_key($in['do'] ?? '');
  $m = scmcp_client_meta($cid);
  if ($do === 'revoke') scmcp_revoke_client($cid);
  if ($do === 'pause' || $do === 'resume') { $m['paused'] = $do === 'pause'; scmcp_client_meta_save($cid, $m); }
  if ($do === 'save') { scmcp_admin_require_license(); scmcp_client_meta_save($cid, array_merge($m, scmcp_controls_from_post($in))); }
  scmcp_admin_back(['tab' => sanitize_key($in['back'] ?? 'sessions'), 'done' => $do]);
});

// Back-compat for the old revoke button
add_action('admin_post_scmcp_revoke', function () {
  scmcp_admin_guard('scmcp_revoke');
  scmcp_revoke_client(sanitize_text_field(wp_unslash($_POST['client_id'] ?? '')));
  scmcp_admin_back(['tab' => sanitize_key($_POST['back'] ?? 'sessions'), 'done' => 'revoke']);
});

add_action('admin_post_scmcp_revoke_all', function () {
  scmcp_admin_guard('scmcp_revoke_all');
  global $wpdb;
  $wpdb->query("UPDATE {$wpdb->prefix}scmcp_tokens SET revoked=1 WHERE revoked=0");
  $s = scmcp_settings(); $s['secret_enabled'] = false; update_option('scmcp_settings', $s, false);
  scmcp_admin_back(['tab' => 'sessions', 'done' => 'revoke_all']);
});

add_action('admin_post_scmcp_export', function () {
  scmcp_admin_guard('scmcp_export');
  scmcp_admin_require_license();
  global $wpdb;
  [$where, $params] = scmcp_log_filters(wp_unslash($_POST));
  $sql = "SELECT ts, client, client_id, user_id, tool, kind, status, args, message, ip, ms FROM {$wpdb->prefix}scmcp_log $where ORDER BY id DESC LIMIT 50000";
  $rows = $wpdb->get_results($params ? $wpdb->prepare($sql, $params) : $sql, ARRAY_A);
  nocache_headers();
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="sitechat-activity-' . gmdate('Y-m-d') . '.csv"');
  $out = fopen('php://output', 'w');
  fputcsv($out, ['time_utc', 'connection', 'connection_id', 'user', 'tool', 'type', 'result', 'arguments', 'message', 'ip', 'ms']);
  foreach ($rows as $r) { $u = get_userdata($r['user_id']); $r['user_id'] = $u ? $u->user_login : ''; fputcsv($out, array_map(function ($v) { return is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; }, $r)); }
  fclose($out);
  exit;
});

/* ================================================================ helpers */

function scmcp_badge($text, $tone) { return '<span class="scb scb-' . esc_attr($tone) . '">' . esc_html($text) . '</span>'; }
function scmcp_status_badge($st) {
  $m = ['ok' => ['Done', 'ok'], 'error' => ['Failed', 'bad'], 'blocked' => ['Blocked', 'warn'], 'confirm' => ['Asked to confirm', 'info'], 'auth_failed' => ['Rejected sign-in', 'bad'], 'rate_limited' => ['Rate limited', 'warn']];
  [$t, $c] = $m[$st] ?? [$st, 'info']; return scmcp_badge($t, $c);
}
function scmcp_kind_badge($k) { $m = ['read' => ['Read', 'muted'], 'write' => ['Change', 'info'], 'danger' => ['Destructive', 'bad'], 'auth' => ['Sign-in', 'muted']]; [$t, $c] = $m[$k] ?? [$k ?: '—', 'muted']; return scmcp_badge($t, $c); }

function scmcp_copy($id, $value, $label = 'Copy') {
  printf('<code class="big" id="%1$s">%2$s</code><button type="button" class="button button-primary" onclick="navigator.clipboard.writeText(document.getElementById(\'%1$s\').textContent);this.textContent=\'Copied ✓\'">%3$s</button>', esc_attr($id), esc_html($value), esc_html($label));
}

function scmcp_switch($k, $label, $help, $s, $danger = false) {
  printf('<label class="sw%s"><input type="checkbox" name="%s" value="1" %s><span><b>%s</b><small>%s</small></span></label>', $danger ? ' danger' : '', esc_attr($k), checked(!empty($s[$k]), true, false), esc_html($label), esc_html($help));
}

/** Access controls fieldset used for new keys and for editing a session. */
function scmcp_controls_fields(array $m) {
  $mods = scmcp_modules(); ?>
  <div class="scmcp-ctl" data-ctl data-level="<?php echo esc_attr($m['level']); ?>">
    <p><b>Access level</b><br>
    <?php foreach (scmcp_levels() as $k => [$l, $h]) printf('<label class="lvl"><input type="radio" name="level" value="%s" %s onchange="this.closest(\'[data-ctl]\').dataset.level=this.value"> <b>%s</b> <small>%s</small></label>', esc_attr($k), checked($m['level'], $k, false), esc_html($l), esc_html($h)); ?></p>
    <div class="custom-mods"><p><b>Allowed modules</b> (Custom)</p><div class="mods">
      <?php foreach ($mods as $k => [$l]) printf('<label><input type="checkbox" name="mods[]" value="%s" %s> %s</label>', esc_attr($k), checked(in_array($k, (array)$m['modules'], true), true, false), esc_html($l)); ?>
      </div><label><input type="checkbox" name="custom_readonly" value="1" <?php checked(!empty($m['custom_readonly'])); ?>> Read-only within these modules</label></div>
    <p><label><b>Allowed IP addresses</b> <small>(optional; comma separated, supports 10.0.0.0/8 and 192.168.1.*). ChatGPT's and Claude's cloud servers use changing IPs, so leave this empty for them. It suits the Claude plugin on a fixed office IP.</small><br>
      <input type="text" name="ips" value="<?php echo esc_attr($m['ips']); ?>" style="width:100%;max-width:520px" placeholder="e.g. 203.0.113.7"></label></p>
    <p><label><b>Note</b> <small>(who/what uses it)</small><br><input type="text" name="note" value="<?php echo esc_attr($m['note']); ?>" style="width:100%;max-width:520px"></label></p>
  </div>
  <?php
}

/* ================================================================== page */

function scmcp_settings_page() {
  $s = scmcp_settings();
  $tab = sanitize_key($_GET['tab'] ?? (scmcp_license_entitled() ? 'keys' : 'license'));
  $tab = ['tools' => 'controls', 'log' => 'activity'][$tab] ?? $tab;
  $tabs = ['license' => 'License', 'keys' => 'Connection keys', 'sessions' => 'Sessions', 'activity' => 'Activity', 'controls' => 'Controls', 'settings' => 'Safety', 'connect' => 'Sign-in (OAuth)', 'secret' => 'Secret URL'];
  ?>
  <div class="wrap scmcp">
    <h1>SiteChat MCP <span class="sub">v<?php echo esc_html(SCMCP_VERSION); ?> · manage this site from ChatGPT &amp; Claude · by <a href="https://odealing.com/" target="_blank" rel="noopener">ODealing</a></span>
      <?php echo $s['enabled'] ? ($s['read_only'] ? scmcp_badge('Read-only mode', 'warn') : scmcp_badge('AI access on', 'ok')) : scmcp_badge('AI access OFF', 'bad'); ?></h1>
    <?php
    if (!empty($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>Saved.</p></div>';
    $done = ['revoke' => 'Access revoked. That connection no longer works.', 'pause' => 'Connection paused. It is refused until you resume it.', 'resume' => 'Connection resumed.', 'save' => 'Permissions saved. They apply from the next request.', 'revoke_all' => 'Everything disconnected: all apps, keys and the secret URL stopped working.'][sanitize_key($_GET['done'] ?? '')] ?? '';
    if ($done) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($done) . '</p></div>';
    if (!is_ssl() && strpos(home_url(), 'https://') !== 0) echo '<div class="notice notice-error"><p><b>Your site is not using HTTPS.</b> ChatGPT and Claude require an https:// address.</p></div>';
    ?>
    <nav class="nav-tab-wrapper"><?php foreach ($tabs as $k => $l) printf('<a href="%s" class="nav-tab %s">%s</a>', esc_url(scmcp_admin_url(['tab' => $k])), $tab === $k ? 'nav-tab-active' : '', esc_html($l)); ?></nav>
    <style>
      .scmcp .sub{font-size:13px;color:#646970;font-weight:400;margin-right:8px}
      .scmcp .card{max-width:1100px;padding:18px 22px;margin-top:14px}.scmcp code.big{display:block;padding:12px 14px;font-size:13px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;word-break:break-all;margin:6px 0}
      .scmcp .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px;max-width:1100px}.scmcp .sw{display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid #dcdcde;border-radius:8px;background:#fff}.scmcp .sw small{display:block;color:#646970}.scmcp .danger{border-color:#d63638}
      .scmcp table.widefat td{vertical-align:top}.scmcp .ok{color:#008a20}.scmcp .bad{color:#d63638}
      .scb{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;line-height:1.6;white-space:nowrap}.scb-ok{background:#e7f7ed;color:#006b1d}.scb-bad{background:#fcebec;color:#b32d2e}.scb-warn{background:#fcf3e0;color:#8a5a00}.scb-info{background:#e8f0fb;color:#1d4f91}.scb-muted{background:#f0f0f1;color:#50575e}.scb-live{background:#00a32a;color:#fff}
      .scmcp .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;max-width:1100px;margin-top:14px}.scmcp .stat{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px}.scmcp .stat b{display:block;font-size:26px;line-height:1.2}.scmcp .stat span{color:#646970}
      .scmcp .lvl{display:block;margin:4px 0}.scmcp .lvl small{color:#646970}.scmcp .mods{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:4px;margin-bottom:6px}
      .scmcp [data-ctl]:not([data-level=custom]) .custom-mods{display:none}
      .scmcp details>summary{cursor:pointer;color:#2271b1}.scmcp pre{white-space:pre-wrap;word-break:break-all;background:#f6f7f7;padding:8px;border-radius:6px;max-height:300px;overflow:auto;font-size:12px}
      .scmcp .mod{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 14px}.scmcp .mod.off{opacity:.65}.scmcp .mod h3{margin:0 0 4px;display:flex;gap:8px;align-items:center;justify-content:space-between;font-size:14px}.scmcp .mod p{margin:0 0 6px;color:#646970}
      .scmcp .tl{display:flex;gap:6px;align-items:flex-start;padding:3px 0;border-top:1px solid #f0f0f1}.scmcp .tl small{color:#646970}
      .scmcp .filters{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:12px 0}.scmcp .filters label{display:flex;flex-direction:column;font-size:12px;color:#50575e}
      .scmcp .row-actions-inline form{display:inline}.scmcp .dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#00a32a;margin-right:4px;animation:scp 1.5s infinite}@keyframes scp{50%{opacity:.3}}
    </style>
    <?php
    if (!scmcp_license_entitled() && !in_array($tab, ['license', 'sessions'], true)) { scmcp_license_locked_panel(); echo '</div>'; return; }
    if (!scmcp_license_entitled() && $tab === 'sessions') echo '<div class="notice notice-warning inline"><p>' . esc_html__('License not active: you can still pause or revoke AI connections here for security. Other settings are locked.', 'sitechat-mcp') . ' <a href="' . esc_url(scmcp_admin_url(['tab' => 'license'])) . '">' . esc_html__('Open License', 'sitechat-mcp') . '</a></p></div>';
    switch ($tab) {
      case 'license': scmcp_license_tab(); break;
      case 'sessions': scmcp_tab_sessions(); break;
      case 'activity': scmcp_tab_activity(); break;
      case 'controls': scmcp_tab_controls($s); break;
      case 'settings': scmcp_tab_safety($s); break;
      case 'connect': scmcp_tab_connect($s); break;
      case 'secret': scmcp_tab_secret($s); break;
      default: scmcp_keys_tab();
    }
    ?>
  </div>
  <?php
}

/* ========================================================== tab: keys */

function scmcp_keys_tab() {
  $uid = get_current_user_id();
  $plain = get_transient('scmcp_newkey_' . $uid);
  if ($plain) delete_transient('scmcp_newkey_' . $uid);
  if ($plain): ?>
    <div class="card" style="border-left:4px solid #00a32a">
      <h2>✅ Key created. Copy what you need now</h2>
      <p><b>These are shown only once.</b> If you lose them, create a new key.</p>
      <h3>1. Claude: SiteChat plugin (manage many sites)</h3>
      <p>In Claude, say <i>"connect my site"</i> and paste this connection key:</p>
      <?php scmcp_copy('scmcp-conn', scmcp_connection_string($plain), 'Copy connection key'); ?>
      <h3 style="margin-top:22px">2. ChatGPT: Developer mode app</h3>
      <p>New app → paste this as the MCP server URL → Authentication: <b>No authentication</b>.</p>
      <?php scmcp_copy('scmcp-gptapp', scmcp_mcp_url() . '/' . $plain, 'Copy ChatGPT app URL'); ?>
      <h3 style="margin-top:22px">3. ChatGPT: Custom GPT (works on every paid plan)</h3>
      <p>GPT editor → Configure → Actions → <b>Create new action</b> → <b>Import from URL</b>:</p>
      <?php scmcp_copy('scmcp-oas', rest_url(SCMCP_NS . '/openapi.json'), 'Copy schema URL'); ?>
      <p>Then Authentication → <b>API Key</b> → Auth type <b>Bearer</b> → paste this API key:</p>
      <?php scmcp_copy('scmcp-apikey', $plain, 'Copy API key'); ?>
      <p>Paste these into the GPT's <b>Instructions</b> box:</p>
      <textarea readonly rows="8" style="width:100%;font-family:monospace" id="scmcp-ins"><?php echo esc_textarea(scmcp_gpt_instructions()); ?></textarea>
      <button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('scmcp-ins').value);this.textContent='Copied ✓'">Copy instructions</button>
      <p><small>Managing several sites in one GPT: add one action per site (Import from URL with each site's schema URL and its own API key).</small></p>
    </div>
  <?php endif; ?>

  <div class="card">
    <h2>Create a connection key</h2>
    <p>A connection key lets Claude or ChatGPT manage this site without a sign-in screen. Create one key per app or person so you can see and control each one in <b>Sessions</b>. The key acts as <b>you (<?php echo esc_html(wp_get_current_user()->user_login); ?>)</b>, limited by the access you choose here.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_newkey'); ?><input type="hidden" name="action" value="scmcp_newkey">
      <p><label><b>Name</b><br><input type="text" name="label" placeholder="e.g. Claude plugin, ChatGPT, Content writer GPT" style="width:100%;max-width:520px" required></label></p>
      <?php scmcp_controls_fields(['level' => 'full', 'modules' => SCMCP_EDITOR_MODULES, 'custom_readonly' => false, 'ips' => '', 'note' => '']); ?>
      <p><label><b>Expires</b> <select name="days"><option value="0">Never (revoke manually)</option><option value="1">After 1 day</option><option value="7">After 7 days</option><option value="30">After 30 days</option><option value="90">After 90 days</option><option value="365">After 1 year</option></select></label></p>
      <button class="button button-primary button-hero">Create key</button>
    </form>
  </div>
  <div class="card"><h2>Your keys</h2><p>All keys and connected apps, with usage, permissions, pause and revoke, are in <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'sessions'])); ?>"><b>Sessions</b></a>.</p>
    <p><b>Claude:</b> install the <b>SiteChat for WordPress</b> plugin in Claude, then paste each site's connection key. One Claude plugin manages all your sites. <b>ChatGPT:</b> use option 2 or 3 above.</p></div>
  <?php
}

/* ====================================================== tab: sessions */

function scmcp_tab_sessions() {
  $all = !empty($_GET['ended']);
  $sessions = scmcp_sessions($all);
  $active = count(array_filter($sessions, function ($s) { return $s->active && $s->live; }));
  $levels = scmcp_levels();
  ?>
  <div class="stats">
    <div class="stat"><b><?php echo $active ? '<span class="dot"></span>' . (int)$active : 0; ?></b><span>active now (last 5 min)</span></div>
    <div class="stat"><b><?php echo count(array_filter($sessions, function ($s) { return $s->live && empty($s->meta['paused']); })); ?></b><span>connections allowed</span></div>
    <div class="stat"><b><?php echo count(array_filter($sessions, function ($s) { return !empty($s->meta['paused']); })); ?></b><span>paused</span></div>
    <div class="stat"><b><?php echo array_sum(array_map(function ($s) { return $s->calls_day; }, $sessions)); ?></b><span>actions in 24 h</span></div>
  </div>
  <div class="card">
    <h2 style="display:flex;justify-content:space-between;align-items:center">Connected apps &amp; keys
      <span style="font-size:13px;font-weight:400"><label><input type="checkbox" id="scmcp-auto" onchange="try{localStorage.scmcpAuto=this.checked?1:''}catch(e){};location.reload()"> Auto-refresh</label> ·
      <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'sessions', 'ended' => $all ? null : 1])); ?>"><?php echo $all ? 'Hide ended' : 'Show revoked & expired'; ?></a></span></h2>
    <script>(function(){var c=document.getElementById('scmcp-auto');try{if(localStorage.scmcpAuto){c.checked=true;setTimeout(function(){location.reload()},30000);}}catch(e){}})();</script>
    <?php if (!$sessions): ?><p>Nothing connected yet. Create a <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'keys'])); ?>">connection key</a> or connect with sign-in.</p><?php else: ?>
    <table class="widefat striped"><thead><tr><th>Connection</th><th>Status</th><th>Access</th><th>Acts as</th><th>Last activity</th><th>Usage</th><th style="width:300px">Manage</th></tr></thead><tbody>
    <?php foreach ($sessions as $x):
      $u = get_userdata($x->user_id);
      $paused = !empty($x->meta['paused']);
      $status = !$x->live ? scmcp_badge('Ended', 'muted') : ($paused ? scmcp_badge('Paused', 'warn') : ($x->active ? '<span class="scb scb-live">● Active now</span>' : scmcp_badge('Idle', 'info')));
      $lvl = $levels[$x->meta['level']][0] ?? 'Full access';
      if ($x->meta['level'] === 'custom') $lvl .= ': ' . implode(', ', array_map(function ($m) { return scmcp_modules()[$m][0] ?? $m; }, (array)$x->meta['modules'])) . (!empty($x->meta['custom_readonly']) ? ' (read-only)' : '');
      $nonce = wp_nonce_field('scmcp_session', '_wpnonce', true, false);
      $hidden = '<input type="hidden" name="action" value="scmcp_session"><input type="hidden" name="client_id" value="' . esc_attr($x->client_id) . '">';
      ?>
      <tr>
        <td><b><?php echo esc_html($x->name); ?></b><br><small><?php echo esc_html($x->type); ?><?php if ($x->meta['note']) echo ' · ' . esc_html($x->meta['note']); ?></small>
          <?php if ($x->created) echo '<br><small>Connected ' . esc_html(scmcp_ago($x->created)) . '</small>'; ?>
          <?php if ($x->expires) echo '<br><small>' . ($x->expires > time() ? 'Expires in ' . esc_html(human_time_diff($x->expires)) : 'Expired') . '</small>'; ?></td>
        <td><?php echo $status; ?></td>
        <td><?php echo esc_html($lvl); ?><?php if ($x->meta['ips']) echo '<br><small>IPs: ' . esc_html($x->meta['ips']) . '</small>'; ?></td>
        <td><?php echo esc_html($u ? $u->user_login : '—'); ?></td>
        <td><?php echo esc_html(scmcp_ago($x->last)); ?><?php if ($x->ip) echo '<br><small>IP ' . esc_html($x->ip) . '</small>'; ?></td>
        <td><?php echo (int)$x->calls_day; ?> today · <?php echo (int)$x->calls; ?> total<br><small><?php echo (int)$x->changes; ?> changes<?php if ($x->errors) echo ' · <span class="bad">' . (int)$x->errors . ' failed/blocked</span>'; ?></small></td>
        <td class="row-actions-inline">
          <a class="button button-small" href="<?php echo esc_url(scmcp_admin_url(['tab' => 'activity', 'client' => $x->client_id])); ?>">Activity</a>
          <?php if ($x->client_id !== 'secret' && $x->live): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php echo $nonce . $hidden; ?><input type="hidden" name="do" value="<?php echo $paused ? 'resume' : 'pause'; ?>"><button class="button button-small"><?php echo $paused ? 'Resume' : 'Pause'; ?></button></form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Revoke this connection? It stops working immediately and cannot be undone.')"><?php echo $nonce . $hidden; ?><input type="hidden" name="do" value="revoke"><button class="button button-small button-link-delete">Revoke</button></form>
            <details style="margin-top:6px"><summary>Permissions</summary>
              <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php echo $nonce . $hidden; ?><input type="hidden" name="do" value="save">
                <?php scmcp_controls_fields($x->meta); ?><button class="button button-primary">Save permissions</button></form>
            </details>
          <?php elseif ($x->client_id === 'secret'): ?><a class="button button-small" href="<?php echo esc_url(scmcp_admin_url(['tab' => 'secret'])); ?>">Settings</a><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
  </div>
  <div class="card" style="border-left:4px solid #d63638">
    <h2>Emergency</h2>
    <p>Disconnect every app, key and the secret URL at once. You'll need to create new keys and reconnect afterwards. To stop AI access temporarily instead, turn off <b>MCP server on</b> in <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'settings'])); ?>">Safety</a>.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Disconnect EVERYTHING now?')"><?php wp_nonce_field('scmcp_revoke_all'); ?><input type="hidden" name="action" value="scmcp_revoke_all"><button class="button button-link-delete">Disconnect everything</button></form>
  </div>
  <?php
}

/* ====================================================== tab: activity */

function scmcp_tab_activity() {
  global $wpdb;
  $t = $wpdb->prefix . 'scmcp_log';
  $f = array_map('sanitize_text_field', wp_unslash(array_intersect_key($_GET, array_flip(['client', 'status', 'kind', 'tool', 'q', 'from', 'to']))));
  [$where, $params] = scmcp_log_filters($f);
  $page = max(1, (int)($_GET['paged'] ?? 1)); $per = 50;
  $count = (int)($params ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t $where", $params)) : $wpdb->get_var("SELECT COUNT(*) FROM $t $where"));
  $sql = "SELECT * FROM $t $where ORDER BY id DESC LIMIT " . (($page - 1) * $per) . ", $per";
  $rows = $params ? $wpdb->get_results($wpdb->prepare($sql, $params)) : $wpdb->get_results($sql);
  $day = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS); $week = gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS);
  $st = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) calls, SUM(kind IN ('write','danger') AND ok=1) changes, SUM(status IN ('error','blocked','rate_limited')) problems, SUM(status='auth_failed') rejected, SUM(status='confirm') confirms FROM $t WHERE ts > %s", $day));
  $top = $wpdb->get_results($wpdb->prepare("SELECT tool, COUNT(*) n FROM $t WHERE ts > %s AND tool<>'(sign-in)' GROUP BY tool ORDER BY n DESC LIMIT 8", $week));
  $clients = $wpdb->get_results("SELECT client_id, MAX(client) client FROM $t WHERE client_id<>'' GROUP BY client_id ORDER BY MAX(id) DESC LIMIT 100");
  $tools = array_keys(scmcp_all_tools()); sort($tools);
  ?>
  <div class="stats">
    <div class="stat"><b><?php echo (int)$st->calls; ?></b><span>actions in 24 h</span></div>
    <div class="stat"><b><?php echo (int)$st->changes; ?></b><span>changes made</span></div>
    <div class="stat"><b class="<?php echo $st->problems ? 'bad' : ''; ?>"><?php echo (int)$st->problems; ?></b><span>failed or blocked</span></div>
    <div class="stat"><b><?php echo (int)$st->confirms; ?></b><span>waited for your OK</span></div>
    <div class="stat"><b class="<?php echo $st->rejected ? 'bad' : ''; ?>"><?php echo (int)$st->rejected; ?></b><span>rejected sign-ins</span></div>
  </div>
  <?php if ($top): ?><div class="card"><b>Most used (7 days):</b> <?php echo implode(' · ', array_map(function ($r) { return '<a href="' . esc_url(scmcp_admin_url(['tab' => 'activity', 'tool' => $r->tool])) . '"><code>' . esc_html($r->tool) . '</code></a> ' . (int)$r->n; }, $top)); ?></div><?php endif; ?>
  <div class="card">
  <form method="get" class="filters"><input type="hidden" name="page" value="sitechat-mcp"><input type="hidden" name="tab" value="activity">
    <label>Connection<select name="client"><option value="">All</option><?php foreach ($clients as $c) printf('<option value="%s" %s>%s</option>', esc_attr($c->client_id), selected($f['client'] ?? '', $c->client_id, false), esc_html($c->client ?: $c->client_id)); ?></select></label>
    <label>Type<select name="kind"><?php foreach (['' => 'All', 'changes' => 'Changes only', 'read' => 'Reads', 'write' => 'Changes (incl. failed)', 'danger' => 'Destructive', 'auth' => 'Sign-ins'] as $k => $l) printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($f['kind'] ?? '', $k, false), esc_html($l)); ?></select></label>
    <label>Result<select name="status"><?php foreach (['' => 'All', 'ok' => 'Done', 'error' => 'Failed', 'blocked' => 'Blocked', 'confirm' => 'Asked to confirm', 'auth_failed' => 'Rejected sign-in', 'rate_limited' => 'Rate limited'] as $k => $l) printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($f['status'] ?? '', $k, false), esc_html($l)); ?></select></label>
    <label>Tool<select name="tool"><option value="">All</option><?php foreach ($tools as $k) printf('<option %s>%s</option>', selected($f['tool'] ?? '', $k, false), esc_html($k)); ?></select></label>
    <label>From<input type="date" name="from" value="<?php echo esc_attr($f['from'] ?? ''); ?>"></label>
    <label>To<input type="date" name="to" value="<?php echo esc_attr($f['to'] ?? ''); ?>"></label>
    <label>Search<input type="search" name="q" value="<?php echo esc_attr($f['q'] ?? ''); ?>" placeholder="page id, text, error…"></label>
    <button class="button">Filter</button> <a class="button-link" href="<?php echo esc_url(scmcp_admin_url(['tab' => 'activity'])); ?>">Reset</a>
  </form>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_export'); ?><input type="hidden" name="action" value="scmcp_export"><?php foreach ($f as $k => $v) printf('<input type="hidden" name="%s" value="%s">', esc_attr($k), esc_attr($v)); ?>
    <p><?php echo esc_html(number_format_i18n($count)); ?> entries<?php echo $where ? ' match' : ''; ?>. Kept for <?php echo (int)scmcp_setting('log_days', 90); ?> days. Times are UTC. <button class="button button-small">Export CSV</button></p></form>
  <table class="widefat striped"><thead><tr><th style="width:130px">Time</th><th>Connection</th><th>Tool</th><th>Type</th><th>Result</th><th>Details</th><th>IP</th><th>ms</th></tr></thead><tbody>
  <?php $mods = scmcp_modules(); $all = scmcp_all_tools();
  foreach ($rows as $r): $u = get_userdata($r->user_id); ?>
    <tr><td><?php echo esc_html($r->ts); ?><br><small><?php echo esc_html(scmcp_ago($r->ts)); ?></small></td>
      <td><?php echo $r->client_id ? '<a href="' . esc_url(scmcp_admin_url(['tab' => 'activity', 'client' => $r->client_id])) . '">' . esc_html($r->client ?: $r->client_id) . '</a>' : esc_html($r->client ?: '—'); ?><br><small><?php echo esc_html($u ? $u->user_login : ''); ?></small></td>
      <td><code><?php echo esc_html($r->tool); ?></code><?php if (isset($all[$r->tool])) echo '<br><small>' . esc_html($mods[$all[$r->tool]['module']][0] ?? '') . '</small>'; ?></td>
      <td><?php echo scmcp_kind_badge($r->kind); ?></td>
      <td><?php echo scmcp_status_badge($r->status ?: ($r->ok ? 'ok' : 'error')); ?></td>
      <td><?php $args = json_decode((string)$r->args, true); $sum = is_array($args) ? implode(', ', array_slice(array_map(function ($k, $v) { return $k . '=' . (is_scalar($v) ? mb_substr((string)$v, 0, 40) : '…'); }, array_keys($args), $args), 0, 4)) : '';
        echo '<small>' . esc_html($sum) . '</small>';
        if ($r->message) echo '<br><small class="' . ($r->ok ? '' : 'bad') . '">' . esc_html(mb_substr($r->message, 0, 160)) . '</small>';
        if (strlen((string)$r->args) > 2 || strlen((string)$r->message) > 160) echo '<details><summary>Full details</summary><pre>' . esc_html(wp_json_encode($args, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n\n" . esc_html((string)$r->message) . '</pre></details>'; ?></td>
      <td><small><?php echo esc_html($r->ip); ?></small></td><td><?php echo (int)$r->ms; ?></td></tr>
  <?php endforeach; if (!$rows) echo '<tr><td colspan="8">No activity' . ($where ? ' matches these filters' : ' yet') . '.</td></tr>'; ?>
  </tbody></table>
  <?php $pages = (int)ceil($count / $per); if ($pages > 1): ?><p><?php for ($i = 1; $i <= min($pages, 30); $i++) printf(' <a class="button %s" href="%s">%d</a>', $i === $page ? 'button-primary' : '', esc_url(add_query_arg(array_merge($f, ['page' => 'sitechat-mcp', 'tab' => 'activity', 'paged' => $i]), admin_url('options-general.php'))), $i); ?></p><?php endif; ?>
  </div>
  <?php
}

/* ====================================================== tab: controls */

function scmcp_tab_controls($s) {
  $byMod = [];
  foreach (scmcp_all_tools() as $t) $byMod[$t['module']][] = $t;
  ?>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_save'); ?><input type="hidden" name="action" value="scmcp_save"><input type="hidden" name="tab" value="controls">
  <div class="card">
    <h2>Modules</h2>
    <p>Switch whole areas on or off for every connection, or open a module to switch single tools. Tools that need a <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'settings'])); ?>">Safety switch</a> or a plugin that isn't active stay hidden from the AI automatically. You can limit each connection further in <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'sessions'])); ?>">Sessions</a>.</p>
    <p><button type="button" class="button" onclick="document.querySelectorAll('.mod details').forEach(function(d){d.open=!d.open})">Expand / collapse all</button></p>
    <div class="grid">
    <?php foreach (scmcp_modules() as $k => [$label, $help]):
      $on = !in_array($k, (array)$s['disabled_modules'], true);
      $tools = $byMod[$k] ?? [];
      $avail = 0; foreach ($tools as $t) if (!scmcp_tool_blocked(array_merge($t, ['module' => '__x']))) $avail++; ?>
      <div class="mod <?php echo $on ? '' : 'off'; ?>">
        <h3><label><input type="checkbox" name="modules[]" value="<?php echo esc_attr($k); ?>" <?php checked($on); ?> onchange="this.closest('.mod').classList.toggle('off',!this.checked)"> <?php echo esc_html($label); ?></label>
          <?php echo scmcp_badge($avail . '/' . count($tools) . ' ready', $avail ? 'ok' : 'muted'); ?></h3>
        <p><?php echo esc_html($help); ?></p>
        <details><summary>Tools</summary>
          <?php foreach ($tools as $t): $why = scmcp_tool_blocked(array_merge($t, ['name' => '__check', 'module' => '__x'])); ?>
            <div class="tl"><input type="checkbox" name="tools[]" value="<?php echo esc_attr($t['name']); ?>" <?php checked(!in_array($t['name'], (array)$s['disabled_tools'], true)); ?>>
              <div><b><?php echo esc_html($t['title'] ?: $t['name']); ?></b> <?php echo scmcp_kind_badge($t['mode']); ?><br><small><code><?php echo esc_html($t['name']); ?></code><?php if ($why) echo ' · <span class="bad">' . esc_html($why) . '</span>'; ?></small></div></div>
          <?php endforeach; if (!$tools) echo '<small>No tools.</small>'; ?>
        </details>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
  <div class="grid" style="margin-top:14px">
    <div class="card" style="margin-top:0"><h2>Rate limit</h2>
      <p><label>Max actions per minute, per connection: <input type="number" name="rate_limit" value="<?php echo (int)$s['rate_limit']; ?>" min="0" max="10000" style="width:90px"></label><br><small>0 = no limit. Stops a runaway AI loop from hammering the site.</small></p></div>
    <div class="card" style="margin-top:0"><h2>Email alerts</h2>
      <p><label>Send to <input type="email" name="notify_email" value="<?php echo esc_attr($s['notify_email']); ?>" style="width:260px"></label></p>
      <p><label><input type="checkbox" name="notify_new_app" value="1" <?php checked($s['notify_new_app']); ?>> A new app is approved with sign-in</label><br>
      <label><input type="checkbox" name="notify_destructive" value="1" <?php checked($s['notify_destructive']); ?>> The AI deletes, updates, installs or changes settings</label><br>
      <label><input type="checkbox" name="notify_failed_auth" value="1" <?php checked($s['notify_failed_auth']); ?>> Someone uses a wrong, revoked or paused key <small>(max 1/hour per IP)</small></label></p></div>
  </div>
  <div class="card" style="margin-top:14px"><h2>Media uploads</h2>
    <p>Applies to images the AI uploads (media_upload, publish_article, upload links, ChatGPT files). Server upload limit: <b><?php echo esc_html(size_format(wp_max_upload_size())); ?></b> for form uploads; upload links using PUT are limited only by the size below. WebP support on this server: <b><?php echo (function_exists('wp_image_editor_supports') && wp_image_editor_supports(['mime_type' => 'image/webp'])) ? 'yes' : 'no (images are kept in their original format)'; ?></b>.</p>
    <p><label><input type="checkbox" name="media_webp" value="1" <?php checked(!empty($s['media_webp'])); ?>> Convert JPEG/PNG to WebP when the file gets smaller</label></p>
    <p><label>Quality <input type="number" name="media_quality" value="<?php echo (int)$s['media_quality']; ?>" min="40" max="100" style="width:70px"></label> &nbsp;
       <label>Max width/height <input type="number" name="media_max_dim" value="<?php echo (int)$s['media_max_dim']; ?>" min="0" max="10000" style="width:90px"> px</label> <small>(0 = keep size)</small></p>
    <p><label>Max file size <input type="number" name="media_max_mb" value="<?php echo (int)$s['media_max_mb']; ?>" min="1" max="512" style="width:70px"> MB</label> &nbsp;
       <label>Max base64 size <input type="number" name="media_base64_max_mb" value="<?php echo (int)$s['media_base64_max_mb']; ?>" min="1" max="50" style="width:70px"> MB</label> &nbsp;
       <label>Upload links expire after <input type="number" name="upload_ttl" value="<?php echo (int)round($s['upload_ttl'] / 60); ?>" min="1" max="1440" style="width:70px"> min</label></p>
  </div>
  <?php submit_button('Save controls'); ?>
  </form>
  <?php
}

/* ======================================================== tab: safety */

function scmcp_tab_safety($s) { ?>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_save'); ?><input type="hidden" name="action" value="scmcp_save"><input type="hidden" name="tab" value="settings">
    <h2>General</h2>
    <div class="grid">
      <?php scmcp_switch('enabled', 'MCP server on', 'Turn off to block all AI access instantly.', $s); ?>
      <?php scmcp_switch('read_only', 'Read-only mode', 'AI can look at everything but change nothing.', $s); ?>
      <?php scmcp_switch('require_confirm', 'Ask before destructive actions', 'Deleting, updates, plugin/theme changes, settings changes need your "yes" in the chat first.', $s); ?>
    </div>
    <h2>Powerful actions</h2>
    <div class="grid">
      <?php scmcp_switch('allow_delete', 'Delete content', 'Trash/delete posts, pages, media, terms, comments.', $s); ?>
      <?php scmcp_switch('allow_extensions', 'Install / update / delete plugins & themes', 'Activating/deactivating installed plugins is always possible.', $s); ?>
      <?php scmcp_switch('allow_users', 'Manage users', 'Create, edit, delete users and change roles.', $s); ?>
      <?php scmcp_switch('allow_options', 'Change plugin settings (raw options)', 'Needed for SEO/cache plugin global settings.', $s); ?>
      <?php scmcp_switch('allow_rest', 'Use any REST API', 'WooCommerce, Jetpack, Elementor, forms, block templates and any plugin with a REST API.', $s); ?>
      <?php scmcp_switch('allow_sql_read', 'Read-only database queries', 'SELECT queries for reports and troubleshooting.', $s); ?>
      <?php scmcp_switch('allow_core', 'Update WordPress core', 'Make sure you have backups.', $s, true); ?>
      <?php scmcp_switch('allow_files', 'Read & edit files', 'Theme files, .htaccess, robots.txt, debug.log. wp-config.php and core files stay blocked.', $s, true); ?>
      <?php scmcp_switch('allow_sql_write', 'Database write queries', 'UPDATE/DELETE SQL. Only for experts; no undo.', $s, true); ?>
    </div>
    <h2>Access</h2>
    <p><label>Who can approve a ChatGPT/Claude connection: <select name="approve_cap">
      <?php foreach (['manage_options' => 'Administrators only (recommended)', 'edit_others_posts' => 'Editors and above', 'publish_posts' => 'Authors and above'] as $k => $l) printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($s['approve_cap'], $k, false), esc_html($l)); ?>
    </select></label><br><small>The AI acts with the permissions of the user who approved it.</small></p>
    <p><label>Keep activity log for <input type="number" name="log_days" value="<?php echo (int)$s['log_days']; ?>" min="1" max="3650" style="width:80px"> days</label></p>
    <?php submit_button(); ?>
  </form>
  <?php
}

/* ======================================================= tab: connect */

function scmcp_tab_connect($s) { $url = scmcp_mcp_url(); ?>
  <div class="card">
    <h2>Connect with sign-in (OAuth)</h2>
    <p>An alternative to connection keys: paste this address into ChatGPT or Claude. You'll be sent to this site to sign in and click <b>Approve</b>. Only <?php echo esc_html($s['approve_cap'] === 'manage_options' ? 'Administrators' : 'users with the "' . $s['approve_cap'] . '" capability'); ?> can approve. Approved apps appear in <b>Sessions</b>.</p>
    <code class="big" id="scmcp-url"><?php echo esc_html($url); ?></code>
    <button class="button" onclick="navigator.clipboard.writeText(document.getElementById('scmcp-url').textContent);this.textContent='Copied ✓'">Copy</button>
  </div>
  <div class="grid" style="margin-top:14px">
    <div class="card" style="margin-top:0"><h3>Claude (claude.ai, desktop &amp; mobile)</h3><ol>
      <li><b>Customize → Connectors</b> (Team/Enterprise owners: <b>Organization settings → Connectors</b>).</li>
      <li><b>Add custom connector</b>, name it and paste the address above.</li>
      <li><b>Connect</b>, sign in to WordPress and click <b>Approve</b>.</li></ol></div>
    <div class="card" style="margin-top:0"><h3>ChatGPT</h3><ol>
      <li>Turn on <b>Developer mode</b>.</li><li>Create an app with the address above and <b>OAuth</b>.</li><li>Sign in to WordPress and click <b>Approve</b>.</li></ol></div>
    <div class="card" style="margin-top:0"><h3>Claude Code / others</h3>
      <p><code>claude mcp add --transport http <?php echo esc_html(sanitize_title(get_bloginfo('name')) ?: 'wordpress'); ?> <?php echo esc_html($url); ?></code> then <code>/mcp</code> to sign in.</p></div>
  </div>
  <div class="card"><h2>Quick test</h2>
    <p>Discovery: <a href="<?php echo esc_url(home_url('/.well-known/oauth-authorization-server')); ?>" target="_blank">/.well-known/oauth-authorization-server</a> should show JSON. A 404 page means your server blocks <code>/.well-known/</code> before WordPress; ask your host to pass <code>/.well-known/oauth-*</code> to index.php.</p>
  </div>
  <?php
}

/* ======================================================== tab: secret */

function scmcp_tab_secret($s) { ?>
  <div class="card">
    <h2>Secret URL (legacy)</h2>
    <p>Prefer <b>Connection keys</b>: each key can be limited, paused and revoked on its own. The secret URL gives full access as you to anyone who has it.</p>
    <?php if ($s['secret_enabled'] && $s['secret_key']): ?><code class="big"><?php echo esc_html(scmcp_mcp_url() . '/' . $s['secret_key']); ?></code><p>Acts as: <b><?php $u = get_userdata($s['secret_user']); echo esc_html($u ? $u->user_login : '—'); ?></b></p><?php endif; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_save'); ?><input type="hidden" name="action" value="scmcp_save"><input type="hidden" name="tab" value="secret">
      <p><label><input type="checkbox" name="secret_enabled" value="1" <?php checked($s['secret_enabled']); ?>> Enable secret URL (acts as you, <?php echo esc_html(wp_get_current_user()->user_login); ?>)</label></p>
      <p><label><input type="checkbox" name="regenerate" value="1"> Generate a new secret (the old URL stops working)</label></p>
      <?php submit_button('Save'); ?>
    </form>
  </div>
  <?php
}

function scmcp_license_locked_panel() {
  $L = scmcp_license_links(); $i = scmcp_license_state_info(); ?>
  <div style="background:#0f1115;color:#e7e9ee;border-radius:14px;padding:34px;max-width:760px;margin-top:18px;border:1px solid #262b36">
    <div style="font-size:40px;line-height:1">🔒</div>
    <h2 style="color:#fff;margin:12px 0 6px"><?php esc_html_e('SiteChat MCP license needed', 'sitechat-mcp'); ?></h2>
    <p style="color:#9aa3b2;font-size:14px;margin:0 0 6px"><?php echo esc_html(sprintf(__('Status: %s.', 'sitechat-mcp'), $i['label'])); ?> <?php esc_html_e('AI website management and these settings are paused until the license is active. Your website, content and settings are not changed.', 'sitechat-mcp'); ?></p>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin:20px 0 6px">
      <a href="<?php echo esc_url(scmcp_admin_url(['tab' => 'license'])); ?>" style="background:#FF7900;color:#111;font-weight:700;border-radius:8px;padding:10px 18px;text-decoration:none"><?php esc_html_e('Activate or check license', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($L['shop']); ?>" target="_blank" rel="noopener" style="border:1px solid #FF7900;color:#FF7900;font-weight:700;border-radius:8px;padding:10px 18px;text-decoration:none"><?php esc_html_e('Buy or renew a plan', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($L['account']); ?>" target="_blank" rel="noopener" style="border:1px solid #FF7900;color:#FF7900;font-weight:700;border-radius:8px;padding:10px 18px;text-decoration:none"><?php esc_html_e('My Account', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($L['api_keys']); ?>" target="_blank" rel="noopener" style="border:1px solid #FF7900;color:#FF7900;font-weight:700;border-radius:8px;padding:10px 18px;text-decoration:none"><?php esc_html_e('License keys', 'sitechat-mcp'); ?></a>
    </div>
    <p style="color:#9aa3b2;font-size:13px;margin-top:14px"><?php esc_html_e('For security you can still pause or revoke existing AI connections under Sessions.', 'sitechat-mcp'); ?></p>
  </div>
  <?php
}
