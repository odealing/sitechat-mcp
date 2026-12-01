<?php
if (!defined('ABSPATH')) exit;

/** Sessions (connected apps & keys) and activity queries, shared by the admin screens and the AI tools. */

/** Build WHERE for activity filters. Returns [sql, params]. */
function scmcp_log_filters(array $f) {
  $w = []; $p = [];
  if (!empty($f['client'])) { $w[] = 'client_id=%s'; $p[] = sanitize_text_field($f['client']); }
  if (!empty($f['status'])) { $w[] = 'status=%s'; $p[] = sanitize_key($f['status']); }
  if (!empty($f['kind'])) {
    if ($f['kind'] === 'changes') $w[] = "kind IN ('write','danger') AND ok=1";
    else { $w[] = 'kind=%s'; $p[] = sanitize_key($f['kind']); }
  }
  if (!empty($f['tool'])) { $w[] = 'tool=%s'; $p[] = sanitize_key($f['tool']); }
  if (!empty($f['q'])) { global $wpdb; $w[] = '(args LIKE %s OR message LIKE %s OR client LIKE %s)'; $l = '%' . $wpdb->esc_like(sanitize_text_field($f['q'])) . '%'; array_push($p, $l, $l, $l); }
  if (!empty($f['from'])) { $w[] = 'ts >= %s'; $p[] = gmdate('Y-m-d 00:00:00', strtotime($f['from'])); }
  if (!empty($f['to'])) { $w[] = 'ts <= %s'; $p[] = gmdate('Y-m-d 23:59:59', strtotime($f['to'])); }
  return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
}

/** All connections (OAuth apps, keys, secret URL) with status and usage. */
function scmcp_sessions($include_ended = false) {
  global $wpdb;
  $now = time();
  $rows = $wpdb->get_results("SELECT c.client_id, c.name, c.meta, c.created, MAX(t.type='apikey') AS is_key, MAX(t.user_id) AS user_id, MAX(t.last_used) AS last_used,
      SUM(t.revoked=0 AND t.expires > $now) AS live, SUM(t.revoked=1) AS revoked, MAX(CASE WHEN t.type='apikey' THEN t.expires ELSE 0 END) AS key_expires
    FROM {$wpdb->prefix}scmcp_clients c JOIN {$wpdb->prefix}scmcp_tokens t ON t.client_id=c.client_id GROUP BY c.client_id, c.name, c.meta, c.created ORDER BY last_used DESC");
  $out = [];
  foreach ($rows as $r) {
    if (!$include_ended && !(int)$r->live) continue;
    $m = json_decode((string)$r->meta, true); $m = (is_array($m) ? $m : []) + ['level' => 'full', 'modules' => [], 'custom_readonly' => false, 'ips' => '', 'paused' => false, 'note' => ''];
    $out[] = (object)['client_id' => $r->client_id, 'name' => $r->name, 'type' => $r->is_key ? 'Connection key' : 'OAuth app', 'user_id' => (int)$r->user_id, 'created' => $r->created, 'live' => (int)$r->live,
      'expires' => $r->is_key && (int)$r->key_expires < 4102444800 ? (int)$r->key_expires : 0, 'meta' => $m];
  }
  if (scmcp_setting('secret_enabled')) $out[] = (object)['client_id' => 'secret', 'name' => 'Secret URL', 'type' => 'Secret URL', 'user_id' => (int)scmcp_setting('secret_user'), 'created' => '', 'live' => 1, 'expires' => 0, 'meta' => ['level' => 'full', 'modules' => [], 'custom_readonly' => false, 'ips' => '', 'paused' => false, 'note' => '']];
  $day = gmdate('Y-m-d H:i:s', $now - DAY_IN_SECONDS);
  foreach ($out as $s) {
    $st = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) total, SUM(ts > %s) day, SUM(ok=0 AND status<>'confirm') errors, SUM(kind IN ('write','danger') AND ok=1) changes, MAX(ts) last_ts FROM {$wpdb->prefix}scmcp_log WHERE client_id=%s", $day, $s->client_id));
    $s->calls = (int)($st->total ?? 0); $s->calls_day = (int)($st->day ?? 0); $s->errors = (int)($st->errors ?? 0); $s->changes = (int)($st->changes ?? 0);
    $s->last = $st->last_ts ?? null;
    $s->ip = $wpdb->get_var($wpdb->prepare("SELECT ip FROM {$wpdb->prefix}scmcp_log WHERE client_id=%s ORDER BY id DESC LIMIT 1", $s->client_id));
    $s->active = $s->last && strtotime($s->last . ' UTC') > $now - 300;
  }
  return $out;
}

function scmcp_ago($ts) { if (!$ts) return 'never'; $t = strtotime($ts . ' UTC'); return $t ? human_time_diff($t, time()) . ' ago' : $ts; }
