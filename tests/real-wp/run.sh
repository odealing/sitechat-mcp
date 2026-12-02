#!/usr/bin/env bash
# Runs all real-WordPress tests. Usage: tests/real-wp/run.sh [dir]   (after setup.sh)
set -e
HERE="$(cd "$(dirname "$0")" && pwd)"; DIR="${1:-/tmp/sitechat-realwp}"; SITE=http://localhost:8080; KEY="$(cat "$DIR/key.txt")"
curl -s -o /dev/null "$SITE/" || (cd "$DIR" && (PHP_CLI_SERVER_WORKERS=6 nohup php -S localhost:8080 -t wp > server.log 2>&1 &) && sleep 1)
echo "== media";            php "$HERE/media-test.php" "$SITE" "$KEY" | tail -1
echo "== upload pipeline";  php "$HERE/upload-pipeline-test.php" "$SITE" "$KEY" "$DIR" | tail -1
export CONN=sitechat_$(printf '{"v":1,"name":"Real WP","site":"%s/","url":"%s/index.php?rest_route=/sitechat/v1/mcp","key":"%s"}' "$SITE" "$SITE" "$KEY" | base64 | tr -d '\n' | tr '+/' '-_' | tr -d '=')
echo "== Claude connector"; SITECHAT_CONFIG="$(mktemp -d)/s.json" WPDIR="$DIR" IMG="$DIR/wp/test-images" node "$HERE/hub-publish-test.mjs" | tail -1
