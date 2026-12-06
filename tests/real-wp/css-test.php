<?php
// Additional CSS (Appearance → Customize → Additional CSS) against a REAL WordPress. Usage: php css-test.php <site-url> <key> <dir>
[$_, $site, $key, $dir] = $argv + [null, 'http://localhost:8080', '', '/tmp/sitechat-realwp'];
$pass = 0; $fail = 0;
function check($n, $c, $i = '') { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n " . (is_string($i) ? substr($i, 0, 400) : json_encode($i)) . "\n"; } }
function call($tool, $args = []) {
  global $site, $key;
  $ch = curl_init("$site/index.php?rest_route=/sitechat/v1/mcp");
  curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new stdClass()]])]);
  $r = json_decode(curl_exec($ch), true)['result'] ?? null;
  $d = json_decode($r['content'][0]['text'] ?? 'null', true);
  return [!empty($r['isError']), $d ?? ($r['content'][0]['text'] ?? '')];
}
function front() { global $site; return (string)file_get_contents("$site/?nocache=" . mt_rand()); }
function wpphp($php) { global $dir; return shell_exec('cd ' . escapeshellarg($dir) . ' && php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"]="localhost:8080"; require "wp/wp-load.php"; ' . $php)); }

wpphp('wp_update_custom_css_post(""); delete_option("scmcp_test_no_edit_css");');
[$e, $d] = call('custom_css_get'); check('read Additional CSS (empty to start)', !$e && $d['css'] === '' && !empty($d['theme']), $d);
[$e, $d] = call('custom_css_set', ['css' => '.scmcp-a{color:red}']); check('add CSS (append by default)', !$e && strpos($d['css'] ?? '', '.scmcp-a{color:red}') !== false, $d);
[$e, $d] = call('custom_css_set', ['css' => '.scmcp-b{color:blue}']); check('append keeps existing CSS', !$e && strpos($d['css'], '.scmcp-a') !== false && strpos($d['css'], '.scmcp-b') !== false, $d);
check('CSS is printed on the live site', strpos(front(), '.scmcp-b{color:blue}') !== false);
[$e, $d] = call('custom_css_set', ['css' => '.scmcp-c{color:green}', 'mode' => 'replace']); check('replace needs confirm', $e && stripos(json_encode($d), 'confirm') !== false, $d);
[$e, $d] = call('custom_css_set', ['css' => '.scmcp-c{color:green}', 'mode' => 'replace', 'confirm' => true]); check('replace with confirm; previous CSS returned for undo', !$e && trim($d['css']) === '.scmcp-c{color:green}' && strpos($d['previous_css'], '.scmcp-b') !== false, $d);
[$e, $d] = call('custom_css_set', ['css' => '.x{color:red']); check('unbalanced braces refused', $e && stripos(json_encode($d), 'brace') !== false, $d);
[$e, $d] = call('custom_css_set', ['css' => '</style><script>alert(1)</script>']); check('HTML/script refused', $e, $d);
[$e, $d] = call('custom_css_get'); check('refused changes left CSS untouched', trim($d['css']) === '.scmcp-c{color:green}', $d);
wpphp('update_option("scmcp_test_no_edit_css", 1);');
[$e, $d] = call('custom_css_set', ['css' => '.y{color:red}']);
check('without edit_css: clear reason and fix (DISALLOW_UNFILTERED_HTML / Administrator), nothing changed', $e && strpos(json_encode($d), 'DISALLOW_UNFILTERED_HTML') !== false && strpos(json_encode($d), 'Administrator') !== false, $d);
[$e, $d] = call('custom_css_get'); check('reading still works without edit_css', !$e && trim($d['css']) === '.scmcp-c{color:green}' && $d['can_edit'] === false, $d);
wpphp('delete_option("scmcp_test_no_edit_css"); wp_update_custom_css_post("");');
echo "RESULT: $pass passed, $fail failed\n";
