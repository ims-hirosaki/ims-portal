#!/usr/bin/env bash
# 検証環境のログイン Cookie を出す。  bash tests/wp-env/cookie.sh staff1 [--json]
#   curl -b "$(bash tests/wp-env/cookie.sh staff1)" http://127.0.0.1:8088/portal/
set -euo pipefail
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WP_DIR="${IMS_WP_DIR:-$(dirname "$REPO_DIR")/ims-wp-test}"
php "$WP_DIR/wp-cli.phar" --allow-root --path="$WP_DIR" \
  eval-file "$REPO_DIR/tests/wp-env/login_cookie.php" "${1:?ユーザー名を指定してください}" ${2:+json}
