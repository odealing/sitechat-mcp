<?php
if (!defined('ABSPATH')) exit;

/**
 * Commercial license: state, activation, verification, entitlement.
 *
 * Authority: Kestrel API Manager + WooCommerce Subscriptions on odealing.com decide whether a license is valid.
 * This plugin never derives expiry from billing dates (lifetime licenses never expire here; pending-cancellation
 * subscriptions stay valid for as long as the store says so).
 *
 * States (scmcp_license_state()):
 *   none            no key / never activated here
 *   active          verified recently
 *   grace           license server unreachable, last successful check within the grace period
 *   overdue         unreachable for longer than the grace period → protected features paused until a check succeeds
 *   inactive        the store says this site's activation is not active (deactivated in My Account, etc.)
 *   revoked         the store refused the key (expired, cancelled, refunded, revoked, unknown key/product)
 *   site_changed    the site URL differs from the activated URL (clone, migration, domain change) → reactivate
 *
 * Stored in option "scmcp_license" (not autoloaded). The key is encrypted with the site's secret keys (wp-config.php),
 * so a database dump alone does not reveal it. Per site on multisite.
 */

function scmcp_license_products() {
  // Product IDs sold by ODealing for SiteChat MCP. Each allows one site.
  return apply_filters('scmcp_license_products', [
    2542 => ['name' => 'Lifetime', 'billing' => 'One-time payment', 'lifetime' => true],
    2544 => ['name' => 'Annual', 'billing' => 'USD 525 / year', 'lifetime' => false],
    2543 => ['name' => 'Monthly', 'billing' => 'USD 47 / month', 'lifetime' => false],
  ]);
}

function scmcp_license_links() {
  $base = untrailingslashit(defined('SCMCP_LICENSE_STORE_URL') ? SCMCP_LICENSE_STORE_URL : 'https://odealing.com');
  return apply_filters('scmcp_license_links', [
    'shop' => $base . '/shop/',              // buy or renew a plan
    'account' => $base . '/my-account/',     // orders, subscriptions, renewals
    'api_keys' => $base . '/my-account/api-keys/', // license keys and activations
    'renew' => $base . '/my-account/',
    'purchase' => $base . '/shop/',
    'support' => $base . '/',
  ]);
}

/**
 * The message ChatGPT / Claude must show when the license is not active: what happened, what was NOT changed,
 * and exactly where to go. Plain text with full URLs so every client can display it.
 */
function scmcp_license_user_message($info = null) {
  $i = $info ?: scmcp_license_state_info();
  $L = scmcp_license_links();
  $site = wp_parse_url(home_url(), PHP_URL_HOST);
  $why = [
    'none' => 'no license is activated on this website',
    'inactive' => 'this website is no longer activated for the license',
    'revoked' => 'the license is not active (expired, cancelled, on hold or refunded)',
    'overdue' => 'the license could not be verified for too long',
    'site_changed' => 'the website address changed, so it needs to be activated again',
  ][$i['state']] ?? 'the license is not active';
  return "SiteChat MCP license check needed on $site: $why. AI website management is paused until the license is active again. Nothing on the website was changed.\n\n"
    . "To continue:\n"
    . "1. Buy or renew a plan: {$L['shop']}\n"
    . "2. Manage your subscription in My Account: {$L['account']}\n"
    . "3. Find your license key and manage activated websites: {$L['api_keys']}\n"
    . "4. In WordPress, open Settings → SiteChat MCP → License, then activate the key or click \"Check license status\".";
}

/* ---------------- storage ---------------- */

function scmcp_license_get() {
  $l = get_option('scmcp_license', []);
  return (is_array($l) ? $l : []) + ['key' => '', 'product_id' => 0, 'product_title' => '', 'instance' => '', 'activated_url' => '', 'activated_at' => 0,
    'status' => 'none', 'message' => '', 'last_success' => 0, 'last_attempt' => 0, 'fail_count' => 0, 'last_error' => '', 'next_retry' => 0, 'counts' => [], 'expiry' => null, 'discovered' => []];
}
function scmcp_license_save(array $l) { update_option('scmcp_license', $l, false); }

function scmcp_license_crypto_key() { return hash('sha256', (defined('AUTH_KEY') ? AUTH_KEY : '') . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '') . 'scmcp-license-v1', true); }
function scmcp_license_encrypt($plain) {
  if ($plain === '') return '';
  if (function_exists('sodium_crypto_secretbox')) { $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, scmcp_license_crypto_key())); }
  if (function_exists('openssl_encrypt')) { $iv = random_bytes(12); $c = openssl_encrypt($plain, 'aes-256-gcm', scmcp_license_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag); return 'o1:' . base64_encode($iv . $tag . $c); }
  return 'p:' . base64_encode($plain);
}
function scmcp_license_decrypt($enc) {
  if (!$enc) return '';
  [$v, $b] = array_pad(explode(':', $enc, 2), 2, '');
  $raw = base64_decode($b, true);
  if ($raw === false) return '';
  if ($v === 's1' && function_exists('sodium_crypto_secretbox_open')) { $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), scmcp_license_crypto_key()); return $p === false ? '' : $p; }
  if ($v === 'o1' && function_exists('openssl_decrypt')) { $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', scmcp_license_crypto_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)); return $p === false ? '' : $p; }
  return $v === 'p' ? $raw : '';
}
function scmcp_license_key() { return scmcp_license_decrypt(scmcp_license_get()['key']); }
function scmcp_license_mask($key) { $k = (string)$key; return $k === '' ? '' : str_repeat('•', max(4, min(20, strlen($k) - 4))) . substr($k, -4); }

/** Unique per installation; regenerated when this site is a clone/moved copy that needs its own activation. */
function scmcp_license_instance($regenerate = false) {
  $i = get_option('scmcp_license_instance');
  if ($regenerate || !$i) { $i = bin2hex(random_bytes(16)); update_option('scmcp_license_instance', $i, false); }
  return $i;
}

/** Canonical site URL used to bind the activation: lowercase host + path, no scheme, no "www.", no trailing slash. */
function scmcp_license_site_id() {
  $u = wp_parse_url(home_url('/'));
  $host = preg_replace('/^www\./', '', strtolower($u['host'] ?? ''));
  return $host . (isset($u['port']) ? ':' . $u['port'] : '') . rtrim(strtolower($u['path'] ?? ''), '/');
}

/* ---------------- settings ---------------- */

function scmcp_license_grace_seconds() {
  $d = (int)scmcp_setting('license_grace_days', 7);
  return max(1, min(14, $d)) * DAY_IN_SECONDS; // never indefinite
}
const SCMCP_LICENSE_RECHECK = 12 * HOUR_IN_SECONDS;

/* ---------------- state & entitlement ---------------- */

function scmcp_license_state() {
  $l = scmcp_license_get();
  if (!$l['key'] || $l['status'] === 'none') return 'none';
  if ($l['activated_url'] && $l['activated_url'] !== scmcp_license_site_id()) return 'site_changed';
  if (in_array($l['status'], ['inactive', 'revoked'], true)) return $l['status'];
  $age = time() - (int)$l['last_success'];
  if ($age > scmcp_license_grace_seconds()) return 'overdue';      // no successful check for too long: never indefinite
  return (int)$l['fail_count'] > 0 ? 'grace' : 'active';
}

/** Central entitlement check. Never grants WordPress capabilities; it is an additional condition. */
function scmcp_license_entitled() {
  $s = scmcp_license_state();
  return in_array($s, ['active', 'grace'], true);
}

function scmcp_license_state_info($state = null) {
  $s = $state ?: scmcp_license_state();
  $l = scmcp_license_get();
  $links = scmcp_license_links();
  $map = [
    'none' => ['Not activated', 'SiteChat MCP needs an active license. Activate it in WordPress → Settings → SiteChat MCP → License.'],
    'active' => ['Active', 'License active.'],
    'grace' => ['Active (offline grace)', 'The license server could not be reached; access continues until ' . wp_date('Y-m-d H:i', (int)$l['last_success'] + scmcp_license_grace_seconds()) . ' while checks retry.'],
    'overdue' => ['Verification overdue', 'The license could not be verified for longer than the grace period. AI features are paused until a check succeeds (Settings → SiteChat MCP → License → Check status).'],
    'inactive' => ['Inactive', 'This website is no longer activated for the license (it was deactivated, e.g. from your ODealing account). Reactivate it in Settings → SiteChat MCP → License.'],
    'revoked' => ['License not active', 'The license server says: ' . ($l['message'] ?: 'the license is not active') . '. Renew at ' . $links['shop'] . ' or check your subscription in My Account (' . $links['account'] . ').'],
    'site_changed' => ['Reactivation needed', 'This site\'s address changed (' . $l['activated_url'] . ' → ' . scmcp_license_site_id() . '), or it is a copy of another site. Each site needs its own activation: deactivate the old site and activate this one in Settings → SiteChat MCP → License.'],
  ];
  return ['state' => $s, 'label' => $map[$s][0] ?? $s, 'message' => $map[$s][1] ?? ''];
}

/* ---------------- API flows ---------------- */

/** Normalise counts from activate/status/deactivate data. */
function scmcp_license_counts(array $d) {
  $o = [];
  foreach (['total_activations_purchased', 'total_activations', 'activations_remaining', 'unlimited_activations'] as $k) if (isset($d[$k])) $o[$k] = $d[$k];
  return $o;
}

/** Best effort: find an expiry / next renewal for our product in status → api_key_expirations (structure varies by version). */
function scmcp_license_find_expiry($exp, $product_id) {
  if (!is_array($exp)) return null;
  $best = null;
  $walk = function ($node) use (&$walk, &$best, $product_id) {
    if (!is_array($node)) return;
    $pid = (int)($node['product_id'] ?? $node['parent_id'] ?? 0);
    if (!$pid || $pid === (int)$product_id) {
      foreach (['next_payment', 'next_payment_date', 'end_date', 'expires', 'expiry', 'access_expires', 'expiration', 'expiration_date'] as $k) {
        if (!empty($node[$k]) && !in_array((string)$node[$k], ['0', 'never'], true)) {
          $t = is_numeric($node[$k]) ? (int)$node[$k] : strtotime((string)$node[$k]);
          if ($t && $t > 946684800 && (!$best || $t < $best['ts'])) $best = ['ts' => $t, 'field' => $k];
        }
      }
    }
    foreach ($node as $v) if (is_array($v)) $walk($v);
  };
  $walk($exp);
  return $best;
}

/** Which of our products does this key own? Uses the documented product_list action. */
function scmcp_license_discover($key, $instance) {
  $r = SCMCP_License_Client::product_list($key, $instance);
  if (!$r['ok']) return ['error' => $r['message'], 'kind' => $r['kind']];
  $b = $r['body'];
  if (empty($b['success'])) return ['error' => SCMCP_License_Client::error_text($b), 'kind' => 'api'];
  $ours = scmcp_license_products(); $found = [];
  $pl = $b['data']['product_list'] ?? [];
  foreach (['wc_subs_resources', 'non_wc_subs_resources'] as $group) {
    foreach ((array)($pl[$group] ?? []) as $it) {
      $pid = (int)($it['product_id'] ?? 0); $parent = (int)($it['parent_id'] ?? $it['product_parent_id'] ?? 0);
      $match = isset($ours[$pid]) ? $pid : (isset($ours[$parent]) ? $parent : 0);
      if ($match) $found[$match] = ['product_id' => $match, 'title' => (string)($it['product_title'] ?? $ours[$match]['name']), 'subscription' => $group === 'wc_subs_resources', 'sub_id' => $it['sub_id'] ?? null];
    }
  }
  // Order of preference when one key holds several: lifetime, annual, monthly
  uksort($found, function ($a, $b) use ($ours) { return array_search($a, array_keys($ours)) <=> array_search($b, array_keys($ours)); });
  return ['products' => array_values($found)];
}

/**
 * Activate this site. $product_id 0 = discover from the key.
 * Returns ['ok' => bool, 'message' => string, 'choose' => [...]?]
 */
function scmcp_license_activate($key, $product_id = 0) {
  $key = trim((string)$key);
  if (!preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $key)) return ['ok' => false, 'message' => 'That does not look like a license key. Copy it from ' . scmcp_license_links()['api_keys']];
  $old = scmcp_license_get();
  // A moved/cloned site (or a new key) gets a fresh instance so it never reuses another site's activation
  $regen = ($old['activated_url'] && $old['activated_url'] !== scmcp_license_site_id());
  $instance = scmcp_license_instance($regen);
  $ours = scmcp_license_products();
  $product_id = (int)$product_id;
  $title = '';
  if ($product_id && !isset($ours[$product_id])) return ['ok' => false, 'message' => 'Unknown package.'];
  if (!$product_id) {
    $d = scmcp_license_discover($key, $instance);
    if (isset($d['error']) && $d['kind'] !== 'api') return ['ok' => false, 'message' => 'Could not reach the license server: ' . $d['error'] . ' Try again in a few minutes.'];
    if (!empty($d['products'])) {
      if (count($d['products']) > 1) {
        $old['discovered'] = $d['products']; scmcp_license_save($old);
        return ['ok' => false, 'choose' => $d['products'], 'message' => 'This key includes several SiteChat MCP packages. Choose which one to use for this site.'];
      }
      $product_id = $d['products'][0]['product_id']; $title = $d['products'][0]['title'];
    } else {
      // product_list unsupported or returned nothing for our products: try every package with the documented activate call.
      // "No licensing resources exist" only means "not this package", so keep going; stop only on a real refusal.
      $last = isset($d['error']) ? (string)$d['error'] : '';
      foreach (array_keys($ours) as $pid) {
        $r = SCMCP_License_Client::activate($key, $pid, $instance);
        if (!$r['ok']) return ['ok' => false, 'message' => 'Could not reach the license server: ' . $r['message']];
        if (!empty($r['body']['success']) && !empty($r['body']['activated'])) return scmcp_license_after_activate($key, $pid, $instance, $r['body'], '');
        $err = SCMCP_License_Client::error_text($r['body']);
        if (stripos($err, 'already') !== false) {
          $s = SCMCP_License_Client::status($key, $pid, $instance);
          if ($s['ok'] && !empty($s['body']['success']) && ($s['body']['status_check'] ?? '') === 'active') return scmcp_license_after_activate($key, $pid, $instance, $s['body'], '');
        }
        if (scmcp_license_is_not_found($err)) { $last = $err; continue; }
        return ['ok' => false, 'message' => scmcp_license_explain($err)];
      }
      return ['ok' => false, 'message' => scmcp_license_not_found_message($last)];
    }
  }
  $r = SCMCP_License_Client::activate($key, $product_id, $instance);
  if (!$r['ok']) return ['ok' => false, 'message' => 'Could not reach the license server: ' . $r['message'] . ' Nothing was changed; try again.'];
  $b = $r['body'];
  if (empty($b['success']) || empty($b['activated'])) {
    $err = SCMCP_License_Client::error_text($b);
    // Same instance already active on the server: confirm with status instead of failing
    if (stripos($err, 'already') !== false) {
      $s = SCMCP_License_Client::status($key, $product_id, $instance);
      if ($s['ok'] && !empty($s['body']['success']) && ($s['body']['status_check'] ?? '') === 'active') return scmcp_license_after_activate($key, $product_id, $instance, $s['body'], $title);
    }
    if (scmcp_license_is_not_found($err)) return ['ok' => false, 'message' => scmcp_license_not_found_message($err)];
    return ['ok' => false, 'message' => scmcp_license_explain($err)];
  }
  return scmcp_license_after_activate($key, $product_id, $instance, $b, $title);
}

/** The store has no license for this key + package (wrong key, wrong package, unpaid order, inactive subscription). */
function scmcp_license_is_not_found($err) {
  $e = strtolower((string)$err);
  foreach (['no licensing resources', 'no api resources', 'could not be found', 'not found', 'does not exist', 'invalid api key', 'no resources'] as $n) if (strpos($e, $n) !== false) return true;
  return false;
}

function scmcp_license_not_found_message($server = '') {
  $L = scmcp_license_links();
  return "The license server did not find a SiteChat MCP license for this key (tried Lifetime, Annual and Monthly). Please check:\n"
    . "• the key is copied exactly from " . $L['api_keys'] . " (no spaces; the API key shown for your SiteChat MCP order or your Master API Key)\n"
    . "• the order is Completed (not Pending payment, On hold or Processing) and, for Monthly or Annual, the subscription is Active: " . $L['account'] . "\n"
    . "• the license still has an unused activation\n"
    . "Need a license? " . $L['shop']
    . ($server !== '' ? "\n(License server said: " . $server . ')' : '');
}

function scmcp_license_explain($err) {
  $e = strtolower($err);
  if (scmcp_license_is_not_found($err)) return scmcp_license_not_found_message($err);
  if (strpos($e, 'cannot activate') !== false || strpos($e, 'no activations remaining') !== false || strpos($e, 'exceed') !== false || strpos($e, 'limit') !== false)
    return $err . ' — Each license allows one website. Deactivate the old website first (in its SiteChat MCP → License tab, or at ' . scmcp_license_links()['api_keys'] . '), then activate this one.';
  return $err;
}

function scmcp_license_after_activate($key, $pid, $instance, array $body, $title) {
  $ours = scmcp_license_products();
  $l = scmcp_license_get();
  $l = array_merge($l, ['key' => scmcp_license_encrypt($key), 'product_id' => (int)$pid, 'product_title' => $title ?: ($ours[$pid]['name'] ?? ''), 'instance' => $instance,
    'activated_url' => scmcp_license_site_id(), 'activated_at' => time(), 'status' => 'active', 'message' => (string)($body['message'] ?? ''),
    'last_success' => time(), 'last_attempt' => time(), 'fail_count' => 0, 'last_error' => '', 'next_retry' => 0, 'counts' => scmcp_license_counts((array)($body['data'] ?? [])), 'discovered' => []]);
  scmcp_license_save($l);
  scmcp_license_check(true); // fetch expiry details
  scmcp_license_clear_update_cache();
  do_action('scmcp_license_activated', (int)$pid);
  return ['ok' => true, 'message' => 'License activated for ' . scmcp_license_site_id() . ($l['product_title'] ? ' (' . $l['product_title'] . ')' : '') . '.'];
}

/** Deactivate on the server and forget the key. $force removes it locally even if the server can't be reached. */
function scmcp_license_deactivate($force = false) {
  $l = scmcp_license_get(); $key = scmcp_license_key();
  if (!$key) { scmcp_license_save(['status' => 'none']); return ['ok' => true, 'message' => 'No license was active.']; }
  $r = SCMCP_License_Client::deactivate($key, $l['product_id'], $l['instance']);
  if (!$r['ok'] && !$force) return ['ok' => false, 'server_unreachable' => true, 'message' => 'Could not reach the license server (' . $r['message'] . '). You can remove the license from this site anyway; the activation then stays in use until you deactivate it in your ODealing account → API Keys.'];
  $ok = $r['ok'] && (!empty($r['body']['deactivated']) || !empty($r['body']['success']));
  scmcp_license_save(['status' => 'none', 'last_attempt' => time()]);
  scmcp_license_clear_update_cache();
  do_action('scmcp_license_deactivated');
  if ($ok) return ['ok' => true, 'message' => 'License deactivated. The activation is free to use on another website.'];
  return ['ok' => true, 'message' => 'License removed from this site.' . ($r['ok'] ? ' The server said: ' . SCMCP_License_Client::error_text($r['body']) : ' The server could not be reached, so free the activation in your ODealing account → API Keys.')];
}

/**
 * Verify with the server (status action). Distinguishes a definite answer from a temporary failure.
 * Not called on ordinary page loads: runs from cron (twice daily), retries with backoff, and on demand.
 */
function scmcp_license_check($force = false) {
  $l = scmcp_license_get(); $key = scmcp_license_key();
  if (!$key || $l['status'] === 'none') return 'none';
  if (!$force && $l['next_retry'] && time() < $l['next_retry']) return scmcp_license_state();
  if (!$force && get_transient('scmcp_license_lock')) return scmcp_license_state();
  set_transient('scmcp_license_lock', 1, 60);
  $l['last_attempt'] = time();
  $r = SCMCP_License_Client::status($key, $l['product_id'], $l['instance']);
  if (!$r['ok']) {
    // temporary: keep status, back off 1h, 2h, 4h … max 12h
    $l['fail_count'] = (int)$l['fail_count'] + 1;
    $l['last_error'] = $r['message'];
    $l['next_retry'] = time() + min(12, 2 ** min(4, $l['fail_count'] - 1)) * HOUR_IN_SECONDS;
    scmcp_license_save($l);
    wp_clear_scheduled_hook('scmcp_license_retry');
    wp_schedule_single_event($l['next_retry'], 'scmcp_license_retry');
    delete_transient('scmcp_license_lock');
    return scmcp_license_state();
  }
  $b = $r['body'];
  $l['fail_count'] = 0; $l['next_retry'] = 0; $l['last_error'] = '';
  if (!empty($b['success'])) {
    $st = (string)($b['status_check'] ?? '');
    $l['counts'] = scmcp_license_counts((array)($b['data'] ?? [])) ?: $l['counts'];
    $l['expiry'] = scmcp_license_find_expiry($b['data']['api_key_expirations'] ?? null, $l['product_id']);
    if ($st === 'active') { $l['status'] = 'active'; $l['last_success'] = time(); $l['message'] = ''; }
    else { $l['status'] = 'inactive'; $l['message'] = 'This website is not activated for the license.'; }
  } else {
    // A definite refusal: expired, cancelled, refunded, revoked, key or product not found
    $l['status'] = 'revoked'; $l['message'] = SCMCP_License_Client::error_text($b);
  }
  scmcp_license_save($l);
  delete_transient('scmcp_license_lock');
  if ($l['status'] !== 'active') scmcp_license_clear_update_cache();
  return scmcp_license_state();
}

/* ---------------- cron ---------------- */

add_action('init', function () {
  if (!wp_next_scheduled('scmcp_license_cron')) wp_schedule_event(time() + 300, 'twicedaily', 'scmcp_license_cron');
});
add_action('scmcp_license_cron', function () { scmcp_license_check(false); });
add_action('scmcp_license_retry', function () { scmcp_license_check(true); });

/**
 * Safety net for sites with broken WP-Cron: an MCP request (never a public page view) may trigger one
 * verification when the last attempt is older than the re-check interval. Rate-limited by the lock and backoff.
 */
function scmcp_license_maybe_check_on_request() {
  $l = scmcp_license_get();
  if (!$l['key'] || $l['status'] === 'none') return;
  if (time() - (int)$l['last_attempt'] > SCMCP_LICENSE_RECHECK && (!$l['next_retry'] || time() >= $l['next_retry'])) scmcp_license_check(false);
}

/* ---------------- enforcement in the MCP layer ---------------- */

/** Tools that work without a license so the AI can explain the situation. */
function scmcp_license_free_tools() { return apply_filters('scmcp_license_free_tools', ['license_status']); }

/** Returns null when allowed, or an error payload. Called by scmcp_call_tool() for every tool call (MCP, GPT Actions, uploads). */
function scmcp_license_gate($tool) {
  if (in_array($tool, scmcp_license_free_tools(), true)) return null;
  scmcp_license_maybe_check_on_request();
  if (scmcp_license_entitled()) return null;
  $i = scmcp_license_state_info();
  $L = scmcp_license_links();
  return [
    'error' => scmcp_license_user_message($i),
    'code' => 'license_' . $i['state'],
    'hint' => 'Show the user this message exactly, including the three links. Do not retry other tools until the license is active.',
    'details' => ['license_status' => $i['label'], 'shop' => $L['shop'], 'my_account' => $L['account'], 'license_keys' => $L['api_keys']],
  ];
}

add_action('scmcp_register_tools', function () {
  scmcp_tool(['name' => 'license_status', 'title' => 'SiteChat license status', 'mode' => 'read', 'cap' => 'read', 'module' => 'system',
    'desc' => 'Checks this site\'s SiteChat MCP license. If it is not active, AI website management is paused: call this and show the user the returned "tell_user" message exactly, with its links. The license key itself is never shown.',
    'run' => function () {
      $l = scmcp_license_get(); $i = scmcp_license_state_info(); $L = scmcp_license_links();
      $ok = scmcp_license_entitled();
      return ['active' => $ok, 'state' => $i['state'], 'label' => $i['label'], 'package' => $l['product_title'] ?: null, 'site' => scmcp_license_site_id(),
        'last_verified' => $l['last_success'] ? gmdate('c', (int)$l['last_success']) : null,
        'tell_user' => $ok ? 'The SiteChat MCP license is active' . ($i['state'] === 'grace' ? ' (the license server is temporarily unreachable; it keeps working while checks retry).' : '.') : scmcp_license_user_message($i),
        'links' => ['shop' => $L['shop'], 'my_account' => $L['account'], 'license_keys' => $L['api_keys']]];
    }]);
});

/* ---------------- uninstall / data ---------------- */
function scmcp_license_clear_update_cache() { delete_site_transient('scmcp_update_info'); }
