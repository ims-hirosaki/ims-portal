# Claude 用の WordPress 検証環境

クラウドのコンテナ内に**本物の WordPress 6.8 + MariaDB** を立て、`ims-portal` を有効化した状態で
画面・権限・REST・ダウンロードを確かめるための仕組み。スタブのスモークテストでは分からない不具合
（4u・4v で見つかった2件など）を、push（＝デプロイ）前に見つけるために使う。

**本番・テスト環境（`portal-site.labs-ims.com`）には一切つながない。** 127.0.0.1 だけで完結する。

## 立てる（コンテナが新しくなるたびに1回）

```bash
bash tests/wp-env/setup.sh           # MariaDB・WordPress・WP-CLI・有効化・確認用ユーザー・サーバー起動
bash tests/wp-env/setup.sh --reset   # WordPress の DB を消して入れ直す（スキーマ変更の確認など）
```

- 何度実行しても安全（入っているものは飛ばす）。
- クラウド環境「ims-portal」のセットアップスクリプトが、MariaDB のインストールと WordPress・WP-CLI の取得を
  セッション開始時に済ませる。その場合 `setup.sh` は数秒で終わる（準備が無ければ初回は約30秒）。
- WordPress 本体はリポジトリの外（既定 `../ims-wp-test`）に置き、プラグインは**シンボリックリンク**。
  リポジトリのファイルを編集すると、そのまま画面に反映される（サーバーの再起動は不要）。
- `wordpress.org` はネットワーク設定で拒否されるため、本体は GitHub の公式ミラー、WP-CLI は GitHub から取る。
- 変えたいとき：`IMS_WP_DIR`（置き場所）・`IMS_WP_PORT`（既定 8088）・`IMS_WP_BRANCH`（既定 `6.8-branch`）。

## 確認用ユーザー（パスワードはユーザー名と同じ）

| ユーザー | ロール | 表示名 | 社員番号 |
|---|---|---|---|
| `staff1` / `staff2` | general_staff（一般社員） | 弘前 一郎 / 津軽 花子 | 1001 / 1002 |
| `approver1` | approver（承認者） | 上長 太郎 | 2001 |
| `hradmin1` | hr_admin（人事管理担当者） | 人事 さくら | 3001 |
| `admin` | administrator | — | — |

所属・事業などのマスタや上長の割り当ては入れていない。確認に必要なら WP-CLI か画面で足す。

## 使う

```bash
# WP-CLI
php ../ims-wp-test/wp-cli.phar --allow-root --path=../ims-wp-test option get ims_db_version

# ログイン状態で curl
curl -b "$(bash tests/wp-env/cookie.sh staff1)" http://127.0.0.1:8088/portal/timecard/

# Playwright 用の Cookie（context.addCookies() にそのまま渡せる JSON）
bash tests/wp-env/cookie.sh staff1 --json > cookies.json
```

- PHP のエラー・警告は `../ims-wp-test/wp-content/debug.log`（`WP_DEBUG_LOG`）。画面には出さない。
- WP-Cron は自動では走らない（`DISABLE_WP_CRON`）。`wp cron event run --due-now` で手動実行する。
- **外部への HTTP 送信はすべて止めてある**（`mu-plugin.php`）。Google Chat 通知などは本物に飛ばず、
  `debug.log` に「[検証環境] 外部送信を止めました: URL」と残る。プラグインには失敗として返るので、
  「外部送信が失敗しても業務処理を止めない」ことの確認にも使える。
- アバター表示は切ってある（gravatar.com に届かずブラウザのコンソールエラーになるため）。
- スモークテストの DB 版（`php tests/smoke/run.php --db`）も、この MariaDB（DB 名 `t`）で動く。

## ファイル

| ファイル | 役割 |
|---|---|
| `setup.sh` | 構築・起動（何度実行しても安全） |
| `router.php` | PHP 内蔵サーバー用のルーター（パーマリンク対応） |
| `mu-plugin.php` | 検証環境だけで読み込む設定（外部送信の停止・更新確認の停止） |
| `login_cookie.php` / `cookie.sh` | ログイン Cookie の発行 |

`tests/` はデプロイでサーバーにも置かれる（この README などの `.md` は除く）が、`tests/.htaccess` で
Web からのアクセスを拒否しており、PHP ファイルは先頭でコマンドライン（または内蔵サーバー）以外なら
何もせず終了する。WordPress からも読み込まれない。
