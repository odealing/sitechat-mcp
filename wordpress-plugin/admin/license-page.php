<?php
if (!defined('ABSPATH')) exit;

/** Settings → SiteChat MCP → License. Always reachable, whatever the license state. */

add_action('admin_post_scmcp_license', function () {
  if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage the SiteChat MCP license.', 'sitechat-mcp'), 403);
  check_admin_referer('scmcp_license');
  $do = sanitize_key($_POST['do'] ?? '');
  $res = ['ok' => true, 'message' => ''];
  switch ($do) {
    case 'activate':
      $key = trim(sanitize_text_field(wp_unslash($_POST['license_key'] ?? '')));
      if ($key === '' && !empty($_POST['use_saved'])) $key = scmcp_license_key();
      $res = scmcp_license_activate($key, (int)($_POST['product_id'] ?? 0));
      break;
    case 'deactivate': $res = scmcp_license_deactivate(false); break;
    case 'force_remove': $res = scmcp_license_deactivate(true); break;
    case 'check':
      $st = scmcp_license_check(true); $i = scmcp_license_state_info($st);
      $res = ['ok' => in_array($st, ['active', 'grace'], true), 'message' => 'Status: ' . $i['label'] . '. ' . $i['message']];
      break;
    case 'check_updates':
      delete_site_transient('scmcp_update_info'); scmcp_update_info(true); delete_site_transient('update_plugins'); wp_update_plugins();
      $u = scmcp_update_status();
      $res = ['ok' => !$u['error'], 'message' => $u['available'] ? 'Version ' . $u['latest'] . ' is available.' : ($u['error'] ? 'Update check failed: ' . $u['error'] : 'SiteChat MCP is up to date.')];
      break;
    case 'grace':
      $s = scmcp_settings(); $s['license_grace_days'] = max(1, min(14, (int)($_POST['grace_days'] ?? 7))); update_option('scmcp_settings', $s, false);
      $res = ['ok' => true, 'message' => 'Offline grace period saved.'];
      break;
  }
  set_transient('scmcp_license_notice_' . get_current_user_id(), $res, 120);
  wp_safe_redirect(admin_url('options-general.php?page=sitechat-mcp&tab=license'));
  exit;
});

/** Admin notice on the Plugins screen and SiteChat pages only (never site-wide nagging). */
add_action('admin_notices', function () {
  if (!current_user_can('manage_options')) return;
  $screen = function_exists('get_current_screen') ? get_current_screen() : null;
  if (!$screen || !in_array($screen->id, ['plugins', 'settings_page_sitechat-mcp'], true)) return;
  if (($_GET['tab'] ?? '') === 'license') return;
  $i = scmcp_license_state_info();
  if ($i['state'] === 'active') return;
  printf('<div class="notice notice-%s"><p><strong>SiteChat MCP:</strong> %s <a href="%s">%s</a></p></div>', $i['state'] === 'grace' ? 'warning' : 'error', esc_html($i['message']), esc_url(admin_url('options-general.php?page=sitechat-mcp&tab=license')), esc_html__('Open License', 'sitechat-mcp'));
});

function scmcp_license_tab() {
  $l = scmcp_license_get(); $info = scmcp_license_state_info(); $links = scmcp_license_links(); $prods = scmcp_license_products();
  $u = scmcp_update_status(); if (!$u['checked']) { scmcp_update_info(false); $u = scmcp_update_status(); }
  $notice = get_transient('scmcp_license_notice_' . get_current_user_id());
  if ($notice) delete_transient('scmcp_license_notice_' . get_current_user_id());
  $key = scmcp_license_key();
  $tone = ['active' => 'ok', 'grace' => 'warn', 'none' => 'muted'][$info['state']] ?? 'bad';
  $c = $l['counts'];
  $fmt = function ($ts) { return $ts ? esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int)$ts)) : '—'; };
  $isLifetime = !empty($prods[$l['product_id']]['lifetime']);
  ?>
  <style>
    .odl{--o:#FF7900;--bg:#0f1115;--card:#171a21;--line:#262b36;--tx:#e7e9ee;--mut:#9aa3b2;background:var(--bg);color:var(--tx);border-radius:14px;padding:26px;max-width:1100px;margin-top:16px;font-size:14px}
    .odl h2,.odl h3{color:#fff;margin:0 0 10px}.odl a{color:var(--o)}.odl small,.odl .mut{color:var(--mut)}
    .odl .top{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:18px}
    .odl .brand{font-weight:700;font-size:18px;letter-spacing:.2px}.odl .brand b{color:var(--o)}
    .odl .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px}
    .odl .card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px}
    .odl .k{color:var(--mut);font-size:12px;text-transform:uppercase;letter-spacing:.06em;margin-bottom:4px}.odl .v{font-size:16px;font-weight:600;word-break:break-word}
    .odl .pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700}
    .odl .ok{background:rgba(34,197,94,.15);color:#4ade80}.odl .warn{background:rgba(255,121,0,.15);color:var(--o)}.odl .bad{background:rgba(239,68,68,.15);color:#f87171}.odl .muted{background:#262b36;color:var(--mut)}
    .odl input[type=text],.odl input[type=password],.odl select,.odl input[type=number]{background:#0b0d11;color:var(--tx);border:1px solid var(--line);border-radius:8px;padding:9px 11px;min-height:40px}
    .odl input:focus,.odl select:focus{border-color:var(--o);box-shadow:0 0 0 2px rgba(255,121,0,.25);outline:0}
    .odl .btn{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--o);background:var(--o);color:#111;font-weight:700;border-radius:8px;padding:9px 16px;cursor:pointer;text-decoration:none;min-height:40px}
    .odl .btn:hover{filter:brightness(1.08)}.odl .btn.ghost{background:transparent;color:var(--o)}.odl .btn.danger{background:transparent;border-color:#f87171;color:#f87171}
    .odl .row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.odl form{margin:0}
    .odl .msg{border-left:4px solid var(--o);background:#1c1f27;padding:10px 14px;border-radius:8px;margin-bottom:16px}.odl .msg.ok{border-color:#4ade80}.odl .msg.bad{border-color:#f87171}
    .odl .links a{margin-right:16px;font-weight:600}.odl hr{border:0;border-top:1px solid var(--line);margin:18px 0}
    .odl details summary{cursor:pointer;color:var(--o)}
  </style>
  <div class="odl">
    <div class="top">
      <div class="brand"><b>ODealing</b> · SiteChat MCP License</div>
      <span class="pill <?php echo esc_attr($tone); ?>"><?php echo esc_html($info['label']); ?></span>
    </div>
    <?php if ($notice): ?><div class="msg <?php echo $notice['ok'] ? 'ok' : 'bad'; ?>"><?php echo wp_kses(make_clickable(nl2br(esc_html($notice['message']))), ['a' => ['href' => [], 'rel' => []], 'br' => []]); ?>
      <?php if (!empty($notice['server_unreachable'])): ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px" onsubmit="return confirm('Remove the license from this site without contacting the server?')"><?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="force_remove"><button class="btn danger"><?php esc_html_e('Remove from this site anyway', 'sitechat-mcp'); ?></button></form>
      <?php endif; ?></div><?php endif; ?>
    <?php if ($info['state'] !== 'active'): ?><div class="msg <?php echo $info['state'] === 'grace' ? '' : 'bad'; ?>"><?php echo esc_html($info['message']); ?></div><?php endif; ?>

    <div class="card" style="margin-bottom:14px">
      <h3><?php echo $key ? esc_html__('License key', 'sitechat-mcp') : esc_html__('Activate your license', 'sitechat-mcp'); ?></h3>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="row" autocomplete="off">
        <?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="activate">
        <input type="password" name="license_key" placeholder="<?php echo $key ? esc_attr(scmcp_license_mask($key)) : esc_attr__('Paste your license key', 'sitechat-mcp'); ?>" style="flex:1;min-width:260px" autocomplete="off" spellcheck="false">
        <?php if ($key): ?><input type="hidden" name="use_saved" value="1"><?php endif; ?>
        <select name="product_id" aria-label="<?php esc_attr_e('Package', 'sitechat-mcp'); ?>">
          <option value="0"><?php esc_html_e('Detect package automatically', 'sitechat-mcp'); ?></option>
          <?php foreach ($prods as $pid => $p) printf('<option value="%d" %s>%s (%s)</option>', (int)$pid, selected((int)$l['product_id'], (int)$pid, false), esc_html($p['name']), esc_html($p['billing'])); ?>
        </select>
        <button class="btn"><?php echo in_array($info['state'], ['active', 'grace'], true) ? esc_html__('Reactivate', 'sitechat-mcp') : esc_html__('Activate license', 'sitechat-mcp'); ?></button>
      </form>
      <?php if (!empty($l['discovered'])): ?><p class="mut"><?php esc_html_e('This key includes several packages:', 'sitechat-mcp'); ?> <?php echo esc_html(implode(', ', array_map(function ($d) { return $d['title'] . ' (#' . $d['product_id'] . ')'; }, $l['discovered']))); ?>. <?php esc_html_e('Pick one above and activate again.', 'sitechat-mcp'); ?></p><?php endif; ?>
      <p class="mut" style="margin-bottom:0"><?php printf(esc_html__('Your key is stored encrypted and is only ever shown masked. Find your key at %s.', 'sitechat-mcp'), '<a href="' . esc_url($links['api_keys']) . '" target="_blank" rel="noopener">' . esc_html($links['api_keys']) . '</a>'); ?></p>
      <?php if ($key): ?>
      <div class="row" style="margin-top:12px">
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="check"><button class="btn ghost"><?php esc_html_e('Check license status', 'sitechat-mcp'); ?></button></form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Deactivate the license on this website? AI features stop here and the activation becomes free for another website.', 'sitechat-mcp')); ?>')"><?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="deactivate"><button class="btn danger"><?php esc_html_e('Deactivate license', 'sitechat-mcp'); ?></button></form>
      </div>
      <?php endif; ?>
    </div>

    <div class="grid">
      <div class="card"><div class="k"><?php esc_html_e('Current package', 'sitechat-mcp'); ?></div><div class="v"><?php echo $l['product_id'] ? esc_html(($l['product_title'] ?: ($prods[$l['product_id']]['name'] ?? '')) . ' · #' . $l['product_id']) : '—'; ?></div><small><?php echo $l['product_id'] ? esc_html($prods[$l['product_id']]['billing'] ?? '') : ''; ?></small></div>
      <div class="card"><div class="k"><?php esc_html_e('Activation status', 'sitechat-mcp'); ?></div><div class="v"><span class="pill <?php echo esc_attr($tone); ?>"><?php echo esc_html($info['label']); ?></span></div></div>
      <div class="card"><div class="k"><?php esc_html_e('Registered website', 'sitechat-mcp'); ?></div><div class="v"><?php echo esc_html($l['activated_url'] ?: '—'); ?></div><?php if ($l['activated_url'] && $l['activated_url'] !== scmcp_license_site_id()): ?><small style="color:#f87171"><?php echo esc_html(sprintf(__('This site is now %s', 'sitechat-mcp'), scmcp_license_site_id())); ?></small><?php endif; ?></div>
      <div class="card"><div class="k"><?php esc_html_e('Activations', 'sitechat-mcp'); ?></div><div class="v"><?php echo isset($c['total_activations']) ? esc_html($c['total_activations'] . ' / ' . (!empty($c['unlimited_activations']) ? '∞' : ($c['total_activations_purchased'] ?? '1'))) : '—'; ?></div><small><?php echo isset($c['activations_remaining']) ? esc_html(sprintf(__('%s remaining', 'sitechat-mcp'), $c['activations_remaining'])) : esc_html__('One website per license', 'sitechat-mcp'); ?></small></div>
      <div class="card"><div class="k"><?php echo $isLifetime ? esc_html__('Expiration', 'sitechat-mcp') : esc_html__('Renewal / expiration', 'sitechat-mcp'); ?></div><div class="v"><?php echo $isLifetime ? esc_html__('Lifetime — never expires', 'sitechat-mcp') : (!empty($l['expiry']['ts']) ? esc_html(wp_date(get_option('date_format'), (int)$l['expiry']['ts'])) : esc_html__('See your account', 'sitechat-mcp')); ?></div><small><?php esc_html_e('Managed by your ODealing subscription', 'sitechat-mcp'); ?></small></div>
      <div class="card"><div class="k"><?php esc_html_e('Last successful verification', 'sitechat-mcp'); ?></div><div class="v"><?php echo $fmt($l['last_success']); ?></div><small><?php echo $l['last_error'] ? esc_html(sprintf(__('Last attempt failed: %s', 'sitechat-mcp'), $l['last_error'])) : esc_html(sprintf(__('Checked twice daily · next: %s', 'sitechat-mcp'), ($n = wp_next_scheduled('scmcp_license_cron')) ? wp_date('H:i', $n) : '—')); ?></small></div>
      <div class="card"><div class="k"><?php esc_html_e('Installed version', 'sitechat-mcp'); ?></div><div class="v"><?php echo esc_html(SCMCP_VERSION); ?></div></div>
      <div class="card"><div class="k"><?php esc_html_e('Latest version', 'sitechat-mcp'); ?></div><div class="v"><?php echo esc_html($u['latest'] ?: '—'); ?></div><small><?php echo $u['available'] ? ($u['can_download'] ? esc_html__('Update available — install it from Dashboard → Updates', 'sitechat-mcp') : esc_html__('Update available — an active license is needed to download it', 'sitechat-mcp')) : ($u['error'] ? esc_html($u['error']) : esc_html__('Up to date', 'sitechat-mcp')); ?></small>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px"><?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="check_updates"><button class="btn ghost"><?php esc_html_e('Check for updates', 'sitechat-mcp'); ?></button></form></div>
    </div>

    <hr>
    <div class="links">
      <a href="<?php echo esc_url($links['shop']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Buy or renew a plan', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($links['account']); ?>" target="_blank" rel="noopener"><?php esc_html_e('My Account', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($links['api_keys']); ?>" target="_blank" rel="noopener"><?php esc_html_e('License keys & activated websites', 'sitechat-mcp'); ?></a>
      <a href="<?php echo esc_url($links['support']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Technical support', 'sitechat-mcp'); ?></a>
    </div>
    <hr>
    <details><summary><?php esc_html_e('Offline grace period and data sent to ODealing', 'sitechat-mcp'); ?></summary>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="row" style="margin:12px 0"><?php wp_nonce_field('scmcp_license'); ?><input type="hidden" name="action" value="scmcp_license"><input type="hidden" name="do" value="grace">
        <label><?php esc_html_e('Keep AI features working for', 'sitechat-mcp'); ?> <input type="number" name="grace_days" min="1" max="14" value="<?php echo (int)scmcp_setting('license_grace_days', 7); ?>" style="width:80px"> <?php esc_html_e('days when the license server cannot be reached (1–14).', 'sitechat-mcp'); ?></label>
        <button class="btn ghost"><?php esc_html_e('Save', 'sitechat-mcp'); ?></button></form>
      <p class="mut"><?php esc_html_e('To activate, verify and update, this site sends to odealing.com over HTTPS: the license key, the package (product) ID, this installation\'s random instance ID, the site address (domain, sent as "object"), the installed plugin version, and the plugin file name. Nothing else — no content, users, emails or visitor data. Verification runs twice a day in the background, never on visitor page views.', 'sitechat-mcp'); ?></p>
      <p class="mut"><?php echo esc_html(sprintf(__('Instance ID: %1$s · Request mode: %2$s', 'sitechat-mcp'), substr((string)$l['instance'], 0, 8) . '…', get_option('scmcp_license_transport', 'body') === 'body' ? __('POST body (key not in URLs)', 'sitechat-mcp') : __('query string (server did not accept POST body)', 'sitechat-mcp'))); ?></p>
    </details>
  </div>
  <?php
}
