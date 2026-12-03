#!/usr/bin/env bash
# Licensing tests: real WordPress (SQLite) + mock Kestrel API Manager over HTTPS with a test CA.
# Needs: PHP 8 (pdo_sqlite, gd, curl), python3, openssl, git. Binds https://localhost:443 and :8443 (run as root or adjust).
set -e
HERE="$(cd "$(dirname "$0")" && pwd)"; T=/tmp/lic
pkill -f mock_api_manager.py 2>/dev/null || true; pkill -f "php -S localhost:808" 2>/dev/null || true; sleep 1
mkdir -p $T && cd $T
if [ ! -f srv.crt ]; then
  openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.crt -days 30 -subj "/CN=SiteChat Test CA" 2>/dev/null
  openssl req -newkey rsa:2048 -nodes -keyout srv.key -out srv.csr -subj "/CN=localhost" 2>/dev/null
  printf "subjectAltName=DNS:localhost\n" > ext
  openssl x509 -req -in srv.csr -CA ca.crt -CAkey ca.key -CAcreateserial -out srv.crt -days 30 -extfile ext 2>/dev/null
  openssl req -x509 -newkey rsa:2048 -nodes -keyout bad.key -out bad.crt -days 30 -subj "/CN=localhost" -addext "subjectAltName=DNS:localhost" 2>/dev/null
fi
cat /etc/ssl/certs/ca-certificates.crt ca.crt > bundle.pem
(nohup python3 "$HERE/mock_api_manager.py" 443 srv.crt srv.key > mock.log 2>&1 &)
(nohup python3 "$HERE/mock_api_manager.py" 8443 bad.crt bad.key > mockbad.log 2>&1 &)   # untrusted certificate
rm -rf /tmp/lic-site1 /tmp/lic-site2
PLUGIN_MODE=copy bash "$HERE/../real-wp/setup.sh" /tmp/lic-site1 | tail -1
cp "$HERE/fixtures/license-test-config.php" /tmp/lic-site1/wp/
cp "$HERE/fixtures/sitechat-license-test.php" /tmp/lic-site1/wp/wp-content/mu-plugins/
sleep 1
php "$HERE/license-test.php" /tmp/lic-site1 /tmp/lic-site2
php "$HERE/admin-http-test.php" /tmp/lic-site1
bash "$HERE/multisite-setup.sh" && php "$HERE/multisite-test.php" /tmp/lic-ms
