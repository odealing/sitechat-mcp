#!/usr/bin/env bash
# Runs all real-WordPress tests. Usage: tests/real-wp/run.sh [dir]   (after setup.sh)
set -e
HERE="$(cd "$(dirname "$0")" && pwd)"; DIR="${1:-/tmp/sitechat-realwp}"; SITE=http://localhost:8080; KEY="$(cat "$DIR/key.txt")"
curl -s -o /dev/null "$SITE/" || (cd "$DIR" && (PHP_CLI_SERVER_WORKERS=6 nohup php -S localhost:8080 -t wp > server.log 2>&1 &) && sleep 1)
# SiteChat 2.0+ needs a license: activate a test key against the mock API Manager (tests/license/run.sh starts it)
cp "$HERE/../license/fixtures/license-test-config.php" "$DIR/wp/"; cp "$HERE/../license/fixtures/sitechat-license-test.php" "$DIR/wp/wp-content/mu-plugins/"
curl -s --cacert /tmp/lic/bundle.pem -X POST https://localhost/__control -H 'Content-Type: application/json' -d '{"op":"reset"}' >/dev/null || { echo "Start the mock license server first (tests/license/run.sh)"; exit 1; }
(cd "$DIR" && php -r '$_SERVER["HTTP_HOST"]="localhost:8080"; require "wp/wp-load.php"; wp_set_current_user(1); $r = scmcp_license_activate("LIFETIME-TEST-KEY-0003"); echo "license: ", $r["message"], "\n";')
echo "== media";            php "$HERE/media-test.php" "$SITE" "$KEY" | tail -1
echo "== additional css";   php "$HERE/css-test.php" "$SITE" "$KEY" "$DIR" | tail -1
echo "== upload pipeline";  php "$HERE/upload-pipeline-test.php" "$SITE" "$KEY" "$DIR" | tail -1
export CONN=sitechat_$(printf '{"v":1,"name":"Real WP","site":"%s/","url":"%s/index.php?rest_route=/sitechat/v1/mcp","key":"%s"}' "$SITE" "$SITE" "$KEY" | base64 | tr -d '\n' | tr '+/' '-_' | tr -d '=')
echo "== Claude connector"; SITECHAT_CONFIG="$(mktemp -d)/s.json" WPDIR="$DIR" IMG="$DIR/wp/test-images" node "$HERE/hub-publish-test.mjs" | tail -1
