# IMS Hirosaki 実装 引き継ぎ書（Phase 5p 完了 / モジュール05 稟議・承認ワークフロー）

- 対象プラグイン：`ims-portal`
- バージョン：**0.10.25-phase5r**（DB_VERSION = **18**）※作成時は 0.10.24-phase5p。その後 5r を追加
- 作成日：2026-12-17
- ブランチ：`claude/focused-galileo-cta57e` → **`main` にマージ済み**（5a〜5q は PR #44 `5a0bc80`、5r は PR #45 `bd15848`。いずれも 2026-12-17）
- 前提：前回の引き継ぎ書は `引き継ぎ書_phase4m.md`（04 交通費・車両借上げ）。その後このブランチで
  **モジュール05（稟議・承認ワークフロー）を 5a〜5p で実装**し、03・04・コア（ヘッダーの🔔）との接続まで済ませた。
- **テスト環境（`portal-site.labs-ims.com`）にはマージ時に自動デプロイ済み。ただし §7 の「デプロイ後の確認」は結果をまだ受け取っていない。** 各スライスの画面・権限・REST は、
  コンテナ内の検証用 WordPress（`tests/wp-env/`）で確認済み（§7）。
- 要件定義書 05 は 5a で完全版に差し替え、以後は**各章に「実装メモ」として実装の決めごとを追記**している（ユーザー確認済みの事項を含む）。
  00 §3.3・03 §2.4/§5.3・04 §3.1 にも接続部分のメモを足した。仕様から外した点は §5。

---

## 0. このドキュメントの使い方（新しいチャットで最初に読む）

1. 現在地＝**モジュール01〜04 が完成、05 も主要部分が完成**（§3）。05 の残りは 06（Google Workspace）待ちのものだけ（§8）。
   **06 のログイン・Chat 通知以外は保留（2026-12-18 ユーザー判断。§8）。**
2. 05 のコードは `src/Module/Approval/`。03・04 との接続は**フィルタ／アクション**で行い、03・04 は 05 を知らない（§2）。
3. **05 は `main` にマージ・デプロイ済み。** デプロイ後に利用者へ依頼する確認は §7 の最後（結果は未報告）。
4. 05 の仕様の正本は `docs/05_approval_workflow.md`。各章末の「実装メモ（Phase 5x）」に実装の判断が書いてある。

---

## 1. プロジェクト概要（変更点のみ）

- **03** 勤怠管理 ✅（5j-1 で「休日の設定」を追加）
- **04** 交通費・車両借上げ ✅（05 の有給承認連動・変更通知を 5j-3・5o-3 で接続）
- **05** 稟議・承認ワークフロー ✅ 主要部分（残りは 06 待ち）
- **06** Google Workspace 連携 ── ログイン（6.1・01 で実装済み）と Chat 通知（6.4・05 で実装済み）以外は**保留**（2026-12-18 ユーザー判断）

---

## 2. 確定済みアーキテクチャ方針（05 の追加分）

### 他モジュールとの接続点

| 種別 | 名前 | 呼ぶ側 | 受ける側 |
|---|---|---|---|
| フィルタ | `ims_approval_confirm_linkage` | `ApprovalService`（決裁完了。DB トランザクション内） | 有給 `PaidLeaveGuard`／遅刻早退・残業 `AttendanceRecordLinkage`／経費・出張手当 `ExpenseClaimLinkage` |
| フィルタ | `ims_approval_cancel_linkage` | `ApprovalService`（管理者取消。トランザクション内） | 同上（`_rollback_snapshot` から巻き戻し） |
| アクション | `ims_approval_decided`（id, log_action, actor, next） | 決裁のコミット後 | `ApprovalNotifier`（Chat）、`PaidLeaveTravelNotice`（最終承認でお知らせを保存） |
| アクション | `ims_approval_cancelled` | 管理者取消のコミット後 | `ApprovalNotifier`、`PaidLeaveTravelNotice`（お知らせを消す） |
| アクション | `ims_timecard_clocked_out`（user_id, work_date, punched_at, log_id） | 02 タイムカード（退勤打刻） | `OvertimeDivergenceAlert`（priority 20） |
| アクション | `ims_attendance_flag_changed` | 03 `AttendanceFlagService::set_flag()` | 04 `CommuteService::on_day_changed`（既存） |
| アクション（新） | `ims_travel_commute_zeroed`（user_id, work_date, old_amount） | 04 `CommuteService::sync_day`（0円より大きい額を0円に直したとき） | `PaidLeaveTravelNotice::collect`（有給の反映中だけ集める） |
| フィルタ | `ims_portal_summary_contribute` | コア `SummaryAggregator` | `ApprovalDashboard`（`badge_count` / `badge_links` / `pending_approvals` / `returned_approvals` / `approver_widgets.pending_list`）、02 `DashboardIntegration`（`badge_links['timecard']`） |

- 決裁完了の連動は**同じトランザクション内**で行い、失敗したら決裁ごと戻す。Chat 通知はコミット後でベストエフォート。
- 書き換える前の勤怠・経費の値は申請の meta `_route_snapshot`（決裁開始時のルート）・`_rollback_snapshot`（取消用）に JSON で保存する。

### 05 内の構成（主なもの）

- 判定（純粋関数）：`ApprovalStateMachine`（状態遷移）、`ApprovalRouteResolver`（承認者の並び）、`ApprovalReviewCalculator`、`PaidLeaveCheck`、
  `AttendanceRecordCalculator`、`ExpenseClaimCalculator`、`OvertimeDivergenceCalculator`、`ApprovalDashboardCalculator`、
  `PaidLeaveTravelNoticeCalculator`、`RouteEditCalculator`、`TypeEditCalculator`、`ReceiptRules`、`ApprovalNotificationBuilder`。
- 保存：`ApprovalRepository`・`RouteRepository`・`TypeRepository`・`ExpenseClaimRepository`・`ReceiptStore`。
- 画面：`ApprovalPage`（ポータル）、`ApprovalReviewView`、`ApprovalViewParts`、`AdminApprovalsPage`、`AdminRoutesPage`、`AdminSettingsPage`。
- 03 側の追加：`HolidayCalendar`（純粋関数。法定休日が所定休日より優先）・`HolidaySettings`・`AdminHolidaySettingsPage`。
- コア側の追加（5p。ユーザー確認済み）：`SummaryAggregator::badge_response()`、`templates/header.php` の🔔、`portal.js` の `setupBell`、`assets/css/bell.css`。

---

## 3. 実装済みの状態

### スライス一覧

| スライス | 内容 | コミット | Ver / DB |
|---|---|---|---|
| 5a | 要件定義書05を完全版に差し替え | 30b4fe3 | （docs） |
| 5b | 稟議のテーブルと初期6種別 | 027d0c1 | 0.10.0 / DB15 |
| 5c | 承認者の並びの決定・ステータス遷移の判定 | 1236add | 0.10.1 |
| 5d | 承認ルート設定画面 | f84c84d | 0.10.2 |
| 5e | 申請の種類の管理 | 0d2646f | 0.10.3 |
| 5f-1 | 新規申請タブ・下書き保存 | 93f603e | 0.10.4 |
| 5f-2 | 申請の提出（＋日時をサイト時刻にする修正 90eb080） | 54c3c7b | 0.10.5 / 0.10.6 |
| 5g | 申請履歴タブ（取り下げ・差し戻しの再提出） | 2e25aaa | 0.10.7 / DB16 |
| 5h | 承認待ち一覧・決裁詳細（承認・差し戻し・却下） | 50f1c6a | 0.10.8 |
| 5i | Google Chat 通知と通知先の設定 | b577506 | 0.10.9 |
| 5j-1 | 03 に休日の設定（法定休日・所定休日） | 32c1012 | 0.10.10 |
| 5j-2 | 有給申請と勤怠の食い違いチェック | b7d7857 | 0.10.11 |
| 5j-3 | 有給の決裁完了で勤怠に反映 | bbd59ab | 0.10.12 |
| 5k | 遅刻・早退／残業の決裁完了で勤怠に記録 | 6818325 | 0.10.13 / DB17 |
| 5l-1 | 稟議管理画面（一覧・フィルタ・サマリー・詳細） | 59fe503 | 0.10.14 |
| 5l-2 | 管理者取消と勤怠の巻き戻し | 1b73c28 | 0.10.15 |
| 5l-3 | 管理者取消の Chat 通知 | dae0c03 | 0.10.16 |
| 5m-1 | 経費精算の申請と領収書の添付 | e7cc05e | 0.10.17 |
| 5m-2 | 経費精算・出張手当の決裁完了で事業別経費に記録 | 76e5036 | 0.10.18 / DB18 |
| 5n-1 | 残業申請と退勤打刻のずれの画面表示 | 3ef58f6 | 0.10.19 |
| 5n-2 | 退勤打刻時のずれの Chat アラート | 2ac9202 | 0.10.20 |
| — | CLAUDE.md の保留項目から残業乖離アラートを外す | 63abfad | （docs） |
| 5o-1 | ダッシュボードのタイル・件数・ステータスカード | b32161a | 0.10.21 |
| 5o-2 | 承認者のダッシュボードに承認待ち一覧 | 7ca5b13 | 0.10.22 |
| 5o-3 | 有給で通勤交通費を0円にしたお知らせ | 302f5cf | 0.10.23 |
| 5p | ヘッダーの🔔に対応が必要な件数 | f12d0c1 | 0.10.24 |
| 5q | この引き継ぎ書 | a26a10b | （docs） |
| 5r | wp-admin の業務に関係ない標準メニューを隠す（コア `AdminMenuCleaner`。00 §4.5。ユーザー確認済み） | 482bb65 | 0.10.25 |

### 画面の一覧（追加分）

| 画面 | 場所 | 使う人 |
|---|---|---|
| 申請 | `/portal/approval/`（タブ：`?tab=new` 新規申請／`history` 申請履歴／`review` 承認待ち。`?receipt=ID` で領収書表示） | 全社員（承認待ちは承認者） |
| 承認ルート設定 | wp-admin 社員管理 > 承認ルート設定 | 人事・システム管理者 |
| 稟議管理 | wp-admin 社員管理 > 稟議管理（`ims-approvals`）：一覧・フィルタ・詳細・管理者取消 | 人事・システム管理者 |
| 稟議の設定 | wp-admin ポータル設定 > 稟議の設定：申請の種類、通知の設定（通知先 URL は暗号化・変更はシステム管理者のみ）、領収書のファイルサイズ | 人事・システム管理者 |
| 休日の設定 | wp-admin 勤怠管理 > 休日の設定 | 人事・システム管理者 |
| ダッシュボード | タイル「申請・承認」（バッジ：差し戻し N＝朱／承認待ち N＝金）、ステータスカード、承認待ち一覧（承認者のみ）、有給で交通費0円のお知らせ | 全社員 |
| ヘッダー🔔 | 件数（99+ まで）。押すと差し戻しがあれば申請履歴、なければ承認待ち、勤怠の未対応はタイムカード | 全社員 |

### REST（`ims/v1`）

- `approval/drafts`・`approval/drafts/{id}`（下書きの保存・更新）・`approval/submit`・`approval/drafts/{id}/submit`・`approval/applications/{id}/submit`（再提出）
- `approval/applications/{id}/withdraw`・`approval/applications/{id}/decide`（承認・差し戻し・却下）
- `approval/receipts`（領収書のアップロード）
- `approval/notices/{id}/dismiss`（交通費0円のお知らせを「確認しました」で消す）
- コア：`portal/summary`（承認待ち一覧を含む）、`portal/badge-count` → `{count, target}`（5p で `target` を追加）

### DB

| DB_VERSION | 内容 |
|---|---|
| 15（5b） | `wp_approval_types`・`wp_approval_routes`・`wp_approvals`・`wp_approval_meta`・`wp_approval_logs` |
| 16（5g） | `wp_approval_logs` の `action` に `submitted`（再提出）を追加 |
| 17（5k） | `wp_daily_attendance` に `overtime_approved`・`overtime_approved_minutes` |
| 18（5m-2） | `wp_expense_claims`（`target_year_month`＝月度、`approval_id`、`is_cancelled`。物理削除しない） |

- 申請 meta：`_route_snapshot`、`_rollback_snapshot`、`_divergence_alert`（ずれアラートの送信記録）。
- user meta：`_ims_receipt_uploads`（未提出の領収書）、`_ims_travel_zero_notices`（交通費0円のお知らせ。最大20件）。
- options：`ims_approval_notify`（通知先。暗号化）、`ims_approval_files`（領収書の上限）、`ims_timecard_settings`（ずれのしきい値・タイムカードの通知先。既存）。
- 領収書はアップロードフォルダの `approvals/` に保存し、`.htaccess` と `index.php` で直接アクセスを禁止。表示はポータルの URL を通す。

---

## 4. 設計判断・落とし穴

1. **承認者は wp-admin の admin-post を使えない**：`AdminAccessPolicy` が管理者以外のロールを wp-admin から追い返すため、
   領収書の表示はポータルの `?receipt=ID` で行う。承認者向けの処理を admin-post に置かないこと。
2. **管理メニューのコールバックは引数に型を付けない**（WordPress が空文字を渡すことがあり TypeError になる）。
3. **有給の反映は勤怠フラグ経由**：`PaidLeaveGuard` が日ごとに 03 の `set_flag` を呼び、04 が `ims_attendance_flag_changed` で通勤を0円にする。
   5o-3 のお知らせは、そのループの前後を `PaidLeaveTravelNotice::begin/end`（try/finally）で囲み、`ims_travel_commute_zeroed` を集めて作る。
4. **提出済みの月度**は、申請・決裁・取消とも受け付けない。決裁前の有給・残業・遅刻早退申請がある月度は勤怠を提出させない。
5. **残業のずれ**は「決裁完了の残業申請の予定終了」と「その日の最後の退勤打刻（取り消したものを除く）」の差の絶対値で判定（しきい値の既定30分）。
   予定終了が開始以下なら翌日扱い。同じ日に複数件あれば一番遅い予定終了と比べる。
6. **ダッシュボードの横並び**：申請のステータスカードを 02 の `.tc-status-row` と 641px 以上で横に並べるため、
   `approval-dashboard.css` で `:has` を使って 02 の行に `inline-grid` を当てている（モジュールをまたぐ CSS。共有 CSS は無変更）。
7. **🔔はコアの仕事**：各モジュールは `badge_count[key]` と `badge_links[key] = ['url','order']` を寄与するだけ。
   件数の合計と「件数のあるキーのうち order が最小の URL」をコアが決める。
8. **検証環境のクッキーと nonce**：`tests/wp-env/cookie.sh` は呼ぶたびに新しいログインセッションを作る。
   REST の nonce は**同じクッキーで** `/portal/approval/` を開いて取ること（別々に呼ぶと 403）。
9. **検証環境では外部送信を止めている**（ログに「外部送信を止めました」）。Chat 送信は「再送待ち」になるのが正常。

---

## 5. 要件定義書の解釈・仕様から外した点

いずれも要件定義書 05 の実装メモに記載済み。ユーザー確認済みのものは「確認済み」と書いた。

| 項目 | 実装した解釈／外した点 |
|---|---|
| 承認待ちの URL | `/portal/approval/review/` ではなく `/portal/approval/?tab=review`（他のタブと同じ形） |
| 領収書の保存先 | 要件は Google Drive。06 が無いため**サーバー内に保存**（直接アクセス禁止）。06 で Drive に移す。必須・1枚だけ（確認済み） |
| 経費の集計月 | `target_year_month` 列に**月度**（03 の締め日設定に従う）で保存（確認済み） |
| 休日 | 法定休日は会社全体で1つの曜日。所定休日は会社の標準＋社員ごと。所定休日の有給は可、法定休日は不可（確認済み。03 §2.4） |
| 残業のずれのアラート | 宛先ごとではなく**1回の Chat 投稿**で、申請者と承認者全員（スキップを除く）の名前を2行目に並べる。通知先はタイムカードの通知先、未設定なら稟議の通知先。しきい値はタイムカードの設定だけで持つ。送信記録はログではなく meta `_divergence_alert` に保存し、申請の経過に「システム 退勤打刻とのずれを検知」として表示 |
| ずれの検知のタイミング | 退勤打刻のときだけ。**退勤打刻の後に残業申請が決裁完了した場合は Chat を送らない**（画面の表示 5n-1 には出る） |
| タイルのバッジ | 差し戻しだけでなく承認待ちの件数も出す（差し戻し優先。色で区別） |
| 交通費0円の通知 | 04 の「スタッフの画面に変更通知」を、ダッシュボード上部のお知らせ（「交通費を見る」「確認しました」）で実装。Chat は送らない |
| チームの今日の状況ウィジェット | 作っていない（05 の範囲外と判断） |
| 🔔 | コアに件数表示を追加（ユーザー確認済み。00 §3.3 の実装メモ） |

---

## 6. テスト環境の作り方

- **検証用 WordPress**：`bash tests/wp-env/setup.sh`（WordPress 6.8 + MariaDB、`127.0.0.1:8088`）。使い方は `tests/wp-env/README.md`。
  - WP-CLI：`php /home/user/ims-wp-test/wp-cli.phar --allow-root --path=/home/user/ims-wp-test`
  - ユーザー：admin(1)・staff1(2)・staff2(3)・approver1(4)・hradmin1(5)。申請の種類：有給1（2段階のルートあり）・遅刻早退2・経費3・残業4・出張5・出張手当6
    （3・4・6 はルートが無いので、試すときは一時的に作る）。
  - 試す前に `db export` でスクラッチに退避し、終わったら `db import` で戻す。
  - コンテナが再起動すると DB が止まる。`setup.sh` を再実行する。
- **スモークテスト**：`php tests/smoke/run.php`（DB も使うなら `--db`）。DB テストの準備：
  ```
  mysql -uroot -e "CREATE DATABASE IF NOT EXISTS t; CREATE USER IF NOT EXISTS 'wp'@'localhost' IDENTIFIED BY 'wp'; GRANT ALL ON t.* TO 'wp'@'localhost';"
  php tests/smoke/db/setup.php
  ```
  5p 時点で **82本すべて成功**。
- デバッグログには以前からの Fatal が5件ある（05 では増やしていない）。

---

## 7. 動作確認状況

### 検証用 WordPress で確認済み
- DB：17→18 の更新で `wp_expense_claims` ができる（それ以前の版も各スライスで確認）。
- 申請〜決裁：有給（2段階）・遅刻早退・残業・経費の提出、承認・差し戻し・却下・取り下げ・再提出、Chat 通知の組み立て。
- 連動：有給の決裁完了で勤怠フラグと通勤0円、残業・遅刻早退の記録、経費の記録、管理者取消での巻き戻し（経費は `is_cancelled=1`）。
- 5n：決裁詳細・承認待ち一覧・稟議管理のずれ表示、実際の退勤打刻でアラート記録ができ経過に出る。
- 5o：staff1・approver1・スマホ幅のダッシュボード。staff1 で出勤→通勤648円→有給申請→2段階承認→0円＋お知らせ→「確認しました」で消える。
- 5p：🔔が staff1 で3（申請履歴へ）、approver1 で1（承認待ちへ）、hradmin1 で非表示。

### デプロイ後にテスト環境で確認すること（ユーザーに依頼する。結果は未報告）
1. wp-admin を開いて `ims_db_version` が **14 → 18** に上がったか。
2. **パーマリンクの再保存**（設定 > パーマリンク で「変更を保存」）。`/portal/approval/` は新しい URL。
3. 領収書フォルダの保護：`https://portal-site.labs-ims.com/wp-content/uploads/approvals/index.php` が **403** になるか（最初の領収書のアップロード後）。
4. 稟議の設定で通知先のチャットルーム URL を登録し、テスト送信が届くか。
5. 承認ルートを各種別に設定し、実際の申請〜決裁が通るか（初期データでは有給以外にルートが無い場合がある）。
6. （5r）人事のアカウントで wp-admin を開くと、左メニューが社員管理・勤怠管理・共通マスタ・ポータル設定だけになり、ダッシュボードを開くと社員管理へ移るか。システム管理者では投稿・メディア・固定ページ・コメントだけ消えているか。

---

## 8. 次にやること

### 06（Google Workspace 連携）で接続するもの ── **保留中**

2026-12-18 ユーザー判断：ログインと Chat 通知以外は「あったらいいな」の機能なので、一旦なしで運用を進める。
再開の依頼があるまで、以下（および 06 の 6.5〜6.10）には手を付けない。

- 決裁完了・取消での Google カレンダーへの予定登録・削除（05 §4）。稟議管理の連携バッジにカレンダーを足す。
- 領収書の Google Drive 保存（今はサーバー内）。
- Chat 送信に失敗したときの Gmail での代替（`ims_chat_notify_failed`）。

### 05 の未実装・改善候補
- 退勤打刻の後に残業申請が決裁完了した場合のずれアラート（今は画面表示のみ）。
- チームの今日の状況ウィジェット。
- 02 タイムカード設定画面の `is-pending` の CSS が使われなくなった（害はない）。

### 以前からの依頼待ち
- 引き継ぎ書 phase3p §8 の「依頼待ち」項目、phase4m §8 の 04 の改善候補は未対応のまま。

---

## 9. 作業の進め方

`引き継ぎ書_phase4m.md` §9 を踏襲。加えて：
- **ブランチ**：`claude/focused-galileo-cta57e` はマージ済み。次の作業は最新の `main` から作ったブランチで行う。
- 新しいモジュールは、要件定義書の該当章を読んでから、スライスの分け方を提案してユーザーの了承を得て進める（05 は 5a〜5p）。
- コア（`templates/`・`portal.js`・`SummaryAggregator` など）を変えるときは、事前にユーザーへ確認する（5p の🔔は確認済み）。
