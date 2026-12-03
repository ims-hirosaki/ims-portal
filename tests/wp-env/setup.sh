#!/usr/bin/env bash
# =====================================================================
# Claude 用の WordPress 検証環境を立てる（クラウドのコンテナ内専用）。
#   MariaDB ＋ WordPress 6.8 ＋ WP-CLI ＋ ims-portal（シンボリックリンク）
#   ＋ ロール別の確認用ユーザー ＋ PHP 内蔵サーバー（既定 127.0.0.1:8088）
#
# 何度実行しても安全（入っているものは飛ばす）。コンテナが作り直されたら、
# もう一度これを実行すれば同じ状態に戻る。
#
#   bash tests/wp-env/setup.sh            # 全部（初回・再起動後）
#   bash tests/wp-env/setup.sh --reset    # WordPress の DB を消して入れ直す
#
# ※ 本番・テスト環境（portal-site.labs-ims.com）には一切つながない。
# ※ パスワードはすべてこのコンテナ内だけの確認用（外から届かない 127.0.0.1）。
# =====================================================================
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WP_DIR="${IMS_WP_DIR:-$(dirname "$REPO_DIR")/ims-wp-test}"
WP_BRANCH="${IMS_WP_BRANCH:-6.8-branch}"
PORT="${IMS_WP_PORT:-8088}"
URL="http://127.0.0.1:${PORT}"
DB_NAME=wptest
SMOKE_DB_NAME=t          # tests/smoke/run.php --db の既定
DB_USER=wp
DB_PASS=wp
WPCLI="$WP_DIR/wp-cli.phar"
RESET=0
[ "${1:-}" = "--reset" ] && RESET=1

log() { printf '\n== %s\n' "$*"; }
wp() { php "$WPCLI" --allow-root --path="$WP_DIR" "$@"; }
SUDO=""; [ "$(id -u)" -ne 0 ] && SUDO="sudo"

# ---------------------------------------------------------------- MariaDB
log "MariaDB"
if ! command -v mariadb >/dev/null 2>&1; then
  $SUDO apt-get update -qq
  DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq mariadb-server >/dev/null
fi
if ! $SUDO mariadb -e "SELECT 1" >/dev/null 2>&1; then
  $SUDO service mariadb start >/dev/null
fi
if [ "$RESET" = 1 ]; then
  $SUDO mariadb -e "DROP DATABASE IF EXISTS ${DB_NAME};"
fi
$SUDO mariadb -e "
  CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
  CREATE DATABASE IF NOT EXISTS ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE IF NOT EXISTS ${SMOKE_DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  GRANT ALL ON ${DB_NAME}.* TO '${DB_USER}'@'localhost';
  GRANT ALL ON ${SMOKE_DB_NAME}.* TO '${DB_USER}'@'localhost';
  FLUSH PRIVILEGES;"
echo "OK（WordPress 用: ${DB_NAME} / スモークテスト用: ${SMOKE_DB_NAME}）"

# -------------------------------------------------------------- WordPress
# wordpress.org はネットワーク設定で拒否されるため、GitHub の公式ミラーを使う。
log "WordPress 本体（${WP_BRANCH}）→ ${WP_DIR}"
if [ ! -f "$WP_DIR/wp-includes/version.php" ]; then
  GIT_LFS_SKIP_SMUDGE=1 git clone -q --depth 1 --branch "$WP_BRANCH" \
    https://github.com/WordPress/wordpress "$WP_DIR"
fi
grep "^\$wp_version" "$WP_DIR/wp-includes/version.php"

log "WP-CLI"
if [ ! -f "$WPCLI" ]; then
  curl -sSfL -o "$WPCLI" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
fi
wp cli version

log "wp-config.php"
if [ ! -f "$WP_DIR/wp-config.php" ]; then
  wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" \
    --dbhost=localhost --skip-check --quiet
  wp config set WP_DEBUG true --raw --quiet
  wp config set WP_DEBUG_LOG true --raw --quiet        # → wp-content/debug.log
  wp config set WP_DEBUG_DISPLAY false --raw --quiet
  wp config set DISABLE_WP_CRON true --raw --quiet     # Cron は手動で回す（wp cron event run --due-now）
  wp config set FS_METHOD direct --quiet
fi
echo OK

log "インストール"
if ! wp core is-installed 2>/dev/null; then
  wp core install --url="$URL" --title="IMS Portal 検証" \
    --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
fi
wp option update timezone_string 'Asia/Tokyo' --quiet
wp option update siteurl "$URL" --quiet
wp option update home "$URL" --quiet
wp rewrite structure '/%postname%/' --quiet
wp option update show_avatars 0 --quiet   # gravatar.com に届かずコンソールエラーになるため
echo OK

log "ims-portal を有効化"
ln -sfn "$REPO_DIR" "$WP_DIR/wp-content/plugins/ims-portal"
mkdir -p "$WP_DIR/wp-content/mu-plugins"
ln -sfn "$REPO_DIR/tests/wp-env/mu-plugin.php" "$WP_DIR/wp-content/mu-plugins/ims-test-env.php"
wp plugin is-active ims-portal 2>/dev/null || wp plugin activate ims-portal
wp rewrite flush --quiet
echo "ims_db_version = $(wp option get ims_db_version 2>/dev/null || echo '(未設定)')"

# ------------------------------------------------- ロール別の確認用ユーザー
log "確認用ユーザー（パスワードはユーザー名と同じ）"
make_user() { # login role 表示名 社員番号
  if ! wp user get "$1" --field=ID >/dev/null 2>&1; then
    wp user create "$1" "$1@example.com" --role="$2" --user_pass="$1" --display_name="$3" --quiet
  fi
  wp user meta update "$1" employee_code "$4" --quiet
  printf '  %-10s %-14s %s\n' "$1" "$2" "$3"
}
make_user staff1    general_staff "弘前 一郎"   1001
make_user staff2    general_staff "津軽 花子"   1002
make_user approver1 approver      "上長 太郎"   2001
make_user hradmin1  hr_admin      "人事 さくら" 3001
printf '  %-10s %-14s %s\n' admin administrator "管理者（WordPress）"

# --------------------------------------------------------- PHP 内蔵サーバー
log "サーバー起動（${URL}）"
if curl -s -o /dev/null "$URL/wp-login.php"; then
  echo "起動済み"
else
  nohup php -S "127.0.0.1:${PORT}" -t "$WP_DIR" "$REPO_DIR/tests/wp-env/router.php" \
    >"$WP_DIR/server.log" 2>&1 &
  for _ in $(seq 1 20); do curl -s -o /dev/null "$URL/wp-login.php" && break; sleep 0.3; done
  echo "起動しました（ログ: $WP_DIR/server.log）"
fi
code=$(curl -s -o /dev/null -w '%{http_code}' "$URL/wp-login.php")
echo "wp-login.php → HTTP $code"
[ "$code" = 200 ] || { echo "サーバーが応答しません。$WP_DIR/server.log を確認してください"; exit 1; }

log "完了"
cat <<MSG
  URL          : $URL
  WordPress    : $WP_DIR
  WP-CLI       : php $WPCLI --allow-root --path=$WP_DIR <コマンド>
  エラーログ   : $WP_DIR/wp-content/debug.log
  ログインCookie: bash $REPO_DIR/tests/wp-env/cookie.sh staff1
  DBテスト     : php $REPO_DIR/tests/smoke/run.php --db
MSG
