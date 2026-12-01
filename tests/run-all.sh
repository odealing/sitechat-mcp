#!/usr/bin/env bash
# Runs every SiteChat test against a simulated WordPress (PHP 7.4+ with pdo_sqlite, Node 18+).
set -e
cd "$(dirname "$0")"
export ADMIN=1
for t in run-tests run-tests2 run-tests4 run-builders run-controls; do echo "== $t"; php $t.php | tail -1; done
echo "== run-tests3"; ADMIN= php run-tests3.php
echo "== hub end-to-end"
export TESTKEY=scmkTESTtestTESTtestTESTtestTESTtestTESTtest1234
php -S 127.0.0.1:8099 router.php >/dev/null 2>&1 & SRV=$!
trap 'kill $SRV' EXIT
sleep 1
SITECHAT_CONFIG="$(mktemp -d)/sites.json" node hub-e2e.mjs | tail -1
