<?php
// TEST SITES ONLY. Trust the test CA for https://localhost (certificate verification stays ON),
// allow the second mock port, and let tests switch the license server URL.
add_filter('http_request_args', function ($a, $url) {
  if (wp_parse_url($url, PHP_URL_HOST) === 'localhost' && stripos($url, 'https://') === 0) $a['sslcertificates'] = getenv('SCMCP_TEST_CA') ?: '/tmp/lic/bundle.pem';
  return $a;
}, 10, 2);
add_filter('http_allowed_safe_ports', function ($p) { $p[] = 8443; return $p; });
add_filter('scmcp_license_api_url', function ($u) { $o = get_option('scmcp_test_api_url'); return $o ?: $u; });
// Tests can simulate a site where WordPress withholds edit_css (e.g. DISALLOW_UNFILTERED_HTML)
add_filter('map_meta_cap', function ($caps, $cap) { if ($cap === 'edit_css' && get_option('scmcp_test_no_edit_css')) return ['do_not_allow']; return $caps; }, 10, 2);
