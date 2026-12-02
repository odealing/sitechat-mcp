<?php
// TEST SITE ONLY: a tool that exhausts memory, to check SiteChat's fatal-error guard.
add_action('scmcp_register_tools', function () {
  scmcp_tool(['name' => 'test_fatal', 'title' => 'Test fatal', 'mode' => 'read', 'cap' => 'read', 'module' => 'system', 'desc' => 'test',
    'run' => function () { ini_set('memory_limit', '64M'); $a = []; while (true) $a[] = str_repeat('x', 1048576); }]);
});
