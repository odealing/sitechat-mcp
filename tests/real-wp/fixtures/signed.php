<?php
// Simulates a temporary signed download link (like ChatGPT's file links): ?f=name&exp=unix&sig=hmac
$f = basename($_GET['f'] ?? ''); $exp = (int)($_GET['exp'] ?? 0); $sig = $_GET['sig'] ?? '';
if (!hash_equals(hash_hmac('sha256', "$f|$exp", 'test-secret'), $sig)) { http_response_code(403); echo 'AccessDenied'; exit; }
if ($exp < time()) { http_response_code(403); echo '<Error>Request has expired</Error>'; exit; }
$p = __DIR__ . '/' . $f; if (!is_file($p)) { http_response_code(404); exit; }
header('Content-Type: ' . (mime_content_type($p) ?: 'application/octet-stream'));
header('Content-Disposition: attachment; filename="' . $f . '"');
readfile($p);
