# IMS Hirosaki 実装 引き継ぎ書（Phase 4m 完了 / モジュール04 の主要部分）

- 対象プラグイン：`ims-portal`
- バージョン：**0.9.21-phase4v**（DB_VERSION = **14**。4n〜4v は §10 に追記）
- 作成日：2026-11-30
- 前提：前回の引き継ぎ書は `引き継ぎ書_phase3p.md`。その後、`main` では 3q（有給日・退勤時の事業別時間の自動割り当て）が入り、
  このブランチ（`claude/eloquent-sagan-74eb0x`）で **モジュール04（交通費・車両借上げ）を 4a〜4m の13スライス**で実装した。
- **本番・テスト環境（`portal-site.labs-ims.com`）では未確認。** ただし 4v の時点で、**本物の WordPress 6.8 + MariaDB を私のコンテナ内に立てた検証用の環境**で、
  主要な画面・権限・REST・ダウンロードを確認した（§6・§7。2件の不具合を見つけて 4u・4v で修正済み）。デプロイ後に §7 の確認項目をテスト環境でも確認すること。
- **要件定義書（`docs/04_travel_expenses.md` ほか）は変更していない。** 実装で解釈した点・仕様から外した点は §5 にまとめた。
  要件定義書へ反映するかはユーザーの判断待ち。

---

## 0. このドキュメントの使い方（新しいチャットで最初に読む）

1. 現在地＝**モジュール01・02・03 が完成、04 は主要部分が完成**（§3）。残りは §8。
2. 04 の画面・処理は `src/Module/Travel/` にある。03 との接続は**フィルタ／アクションで行い、03 は 04 を知らない**（§2）。
   例外として、勤怠画面と管理者の勤務表の確認は 04 の View クラスを直接呼んでいる（同一プラグイン内。要件定義書 04 §1）。
3. 作業の進め方は `引き継ぎ書_phase3f.md` §9・`引き継ぎ書_phase3p.md` §9 を踏襲（1スライス＝1コミット、PR はまだ作っていない）。
4. このブランチは**まだ PR になっていない**。マージするときは PR を作る（ユーザーの依頼が必要）。

---

## 1. プロジェクト概要（変更点のみ）

- **03** 勤怠管理 ✅
- **04** 交通費・車両借上げ ✅ 主要部分（残りは §8）
- **05** 稟議・承認ワークフロー ── 未着手（04 の有給承認連動は 05 待ち）
- **06** Google Workspace 連携 ── 未着手

---

## 2. 確定済みアーキテクチャ方針（04 の追加分）

### 03 ↔ 04 の接続点（すべて 03 側に1行ずつ足したもの）

| 種別 | 名前 | 呼ぶ側（03） | 受ける側（04） |
|---|---|---|---|
| アクション | `ims_attendance_flag_changed`（user_id, work_date, old, new） | `AttendanceFlagService::set_flag()` | `CommuteService::on_day_changed`（有給・振替休の0円処理を同期） |
| フィルタ | `ims_monthly_summary_submit_check`（null, user_id, ym） | `MonthlySummaryService::submit()` | `SubmitCheck::filter`（事業未設定の通勤費があれば `WP_Error`） |
| フィルタ | `ims_monthly_statement_expenses`（null, user_id, ym） | `MonthlyStatementView::render()` | `StatementExpenses::filter`（事業別内訳。応答が無ければ「準備中」表示） |
| アクション | `ims_monthly_submissions_downloads`（ym） | `AdminMonthlySubmissionsPage::render_csv_download()` | `TravelCsvExportPage::render_buttons`（CSV・印刷ボタン） |
| アクション | `ims_attendance_grid_admin_head_actions`（user_id, ym） | `AdminAttendanceGridPage::render_target()` | `TravelPrintPage::render_button`（1人分の印刷ボタン） |

- 02 のフック `ims_timecard_punched`（出勤打刻）・`ims_timecard_punch_added` も 04 が受けている（通勤費の自動生成）。
- 03 の画面に 04 のタブを足している（直接呼び出し）：`AttendanceGridPage`（スタッフ画面の「交通費」「車両借り上げ」タブ）、
  `AdminAttendanceGridPage`（管理者の同タブ。**読み取り専用**で `TravelTabView::render(..., true)` / `VehicleTabView::render(..., true, $url_for)`）。
- **ロックは専用の列を持たない。** 04 の編集・自動生成は、すべて `MonthlySummaryService::is_editable()`（提出済み以降は不可）を見る。
  差し戻し後は自動で編集が再開できる。

### 04 内の構成（`src/Module/Travel/`）

- **純粋関数（DB/WPに触れない）**：`ExpenseCalculator`（金額計算）、`CommutePlanner`（自動生成の判定）、`GasolinePriceCalculator`、
  `BusinessSuggester`、`CommuteEditCalculator`、`VehicleRentalCalculator`、`VehicleTabCalculator`、`TravelTabCalculator`、
  `StatementExpensesCalculator`、`TravelCsvBuilder`。画面と処理で二重に判定しない。
- **サービス／リポジトリ**：`CommuteService`（通勤費の生成）、`CommuteEditService`（事業・往復片道の編集、事業の自動設定）、
  `VehicleRentalService`（借り上げの追加・修正・削除）、`GasolinePriceService`（単価変更と一括再計算）、`ExpenseRepository`、
  `TravelCsvExportService`、`StatementExpenses`、`SubmitCheck`。
- **画面**：`TravelTabView`・`VehicleTabView`（スタッフ）、`AdminCalcRulesPage`・`AdminGasolinePricePage`（ポータル設定）、
  `TravelCsvExportPage`・`TravelPrintPage`（管理者のダウンロード）。書き込みの REST は `RestController`、JS は `assets/js/travel-tab.js`。
- CSS は `assets/css/travel-tab.css`（`.tv-`）・`travel-print.css`（`.tp-`）。共有CSSは変更していない。

### 金額計算（04 §2.2・§3.1・§3.2）

- **距離を先に丸めてから金額**（切り捨て／四捨五入／切り上げ。`CalcSettings`、既定は切り捨て）、金額は円未満切り捨て。
  距離は 1/100km、単価は 1/100円 の整数にして計算する（浮動小数点の誤差を出さない）。
- **通勤の `distance_km` は「往復距離」を保存**（片道×2）。`commute_type = one_way` のときは半分で計算する。
  車両借り上げの `distance_km` は**片道距離**で、往復は `is_round_trip`。
- **単価**：社員個別 `travel_unit_price` があればそれ、無ければ組織共通単価（`wp_gasoline_price_history` の最新行）、どちらも無ければ 0円
  （`CommutePlanner::resolve_unit_price`）。

---

## 3. 実装済みの状態

| スライス | 内容 | Ver |
|---|---|---|
| 4a | テーブル（`wp_travel_expenses`・`wp_gasoline_price_history`）、金額計算、距離の丸め設定の保存。**DB_VERSION 12→13** | 0.9.0 |
| 4b | ポータル設定 > 交通費の計算ルール（距離の丸め） | 0.9.1 |
| 4c | ポータル設定 > ガソリン単価の変更（入力→確認→実行、履歴、確定月を除く一括再計算、トランザクション） | 0.9.2 |
| 4d | 通勤交通費の自動生成（出勤打刻・勤怠フラグ連動。有給・振替休は0円、半日休は全額、欠勤は作らない。べき等） | 0.9.3 |
| 4e | スタッフ画面「交通費」タブ（1日ずつの一覧・事業の色・事業別の参考集計）。開いたとき通勤費を作り足す | 0.9.4 |
| 4f | 事業の選択・往復/片道の変更（REST）、事業のサジェスト（1事業だけの日は自動設定、複数は最多に「（候補）」） | 0.9.5 |
| 4g | 通勤の事業が未設定なら月次提出をブロック（提出前に通勤費を作り足し・自動設定） | 0.9.6 |
| 4h | 「車両借り上げ」タブ（追加・削除、事業ごとの明細と小計、事業チップ） | 0.9.7 |
| 4i | 集計表タブに交通費・車両借り上げの事業別内訳と総支給額（最終承認後のみ） | 0.9.8 |
| 4j | 管理者の「勤務表の確認」に交通費・車両借り上げのタブ（読み取り専用。何も書き込まない） | 0.9.9 |
| 4k | 確定済みの CSV（日ごとの明細・事業別の集計。UTF-8 BOM付き、数式の無害化） | 0.9.10 |
| 4l | 印刷用の明細（1人1ページ・A4縦・ブラウザでPDF保存。確定済みの月度のみ） | 0.9.11 |
| 4m | 車両借り上げ行の修正 | 0.9.12 |

### 画面の一覧（追加分）

| 画面 | 場所 | 使える人 |
|---|---|---|
| 交通費タブ／車両借り上げタブ | `/portal/attendance/?tab=travel` / `?tab=vehicle` | 全員（本人分） |
| 交通費の計算ルール | wp-admin `ims-travel-calc-rules`（ポータル設定） | hr_admin 以上（`ims_manage_masters`） |
| ガソリン単価の変更 | wp-admin `ims-gasoline-price`（ポータル設定） | hr_admin 以上 |
| 管理者の交通費・車両借り上げタブ | wp-admin `ims-attendance-grid&tab=travel|vehicle` | 既存の勤務表の確認と同じ（approver は担当のみ） |
| 交通費CSV（明細・集計）／印刷（全員分） | wp-admin 月次提出状況のダウンロード欄 | 人事管理担当者以上（`ims_run_closing`） |
| 交通費の印刷（1人分） | 勤務表の確認の見出し（確定済みの月のみ） | 閲覧できる社員のみ（`ims_approve`＋担当） |

### REST（`ims/v1`）

- `POST travel/commute/{id}`（事業・往復/片道）、`POST travel/vehicle`（追加）、`POST travel/vehicle/{id}`（修正）、`DELETE travel/vehicle/{id}`。
  すべて本人分のみ（対象ユーザーはセッションから取る）。提出済み以降は 403（`month_locked`）。

### DB

- **DB_VERSION 12 → 13**：`wp_travel_expenses`・`wp_gasoline_price_history` を新規追加（4a のみ。それ以降の DB 変更なし）。
  要件定義書 §5 のDDLどおり。MariaDB 10.11 で作成できることを確認済み。

---

## 4. 設計判断・落とし穴

1. **GET で書き込む箇所が2つある**：スタッフの交通費タブを開くと `CommuteService::sync_period()` と事業の自動設定が走る
   （編集できる月度のみ）。運用開始前の打刻の補完と、提出時の取りこぼし防止のため。**管理者の閲覧画面では走らない**（読み取り専用）。
2. **提出前の補完**：`SubmitCheck::filter` は、チェックの前に通勤費を作り足す。提出するとロックされ以後作れなくなるため。
3. **根拠の無くなった通勤レコードは削除する**（4q。ユーザー確認済み）：提出前の月度で、出勤打刻も有給・振替休も無い日の行を、
   同期のとき（打刻・打刻の追加・打刻の取り消し・勤怠フラグ変更・交通費タブを開く・提出）に消す。スタッフが事業を選んでいても消す。
   車両借り上げ・他の社員・提出済み以降の月度は消さない。
4. **車両借り上げの削除は物理削除**（提出前の月度の自分の行のみ。確定後は不可）。履歴は残していない。
5. **4c の一括再計算は、社員個別の交通費単価（01）を持つ社員を対象外にする**（4o。ユーザー確認済み）。組織共通単価の変更は個別単価のない社員にだけ効く。個別単価の変更は 01 の画面で行い、過去の明細は自動では直らない。
6. **月度の判定**：ガソリン単価の適用開始月・確定済みの判定は、03 の年月ラベル（締め日設定に従う）で行う。20日締めなら 9/25 は10月度。
7. **テストの DB**：`tests/smoke/db/setup.php` は 03・04・02（`attendance_logs`）のテーブルを作り直す。`miniwpdb.php` に `get_col` を足した。
   DBテストは各自の `$wpdb` スタブ・オートローダーで実クラスを使う（`Capabilities`・`UserRepository` だけスタブ）。

---

## 5. 要件定義書の解釈・仕様から外した点（要件定義書は未変更。ユーザー確認待ち）

| 項目 | 実装した解釈／外した点 |
|---|---|
| 通勤 `distance_km` | **解消済み（2026-12-03・ユーザー確認）**：実装どおり往復距離を保存する。要件定義書 04 の §3.1 に保存方法を追記し、§3.3② のあいまいな文言（「片道距離を半分ずつ」）を「往復距離の半分（＝片道距離）」に直した。分割した往路・復路も、各件が同じ往復距離を持ち `one_way` として半分で計算する（4t） |
| 車両借り上げの金額 | **解消済み（2026-12-03・ユーザー確認）**：実装どおり、実距離（往復は2倍にしてから）を距離小数処理設定で丸め、単価を掛けて円未満切り捨て（例：2.5km → 2km）。要件定義書 04 の §3.2 の式・例の表（8.5km片道 178円→168円）と §5.1 の式を、§2.2 に合わせて直した |
| 単価の取得元 | **解消済み（2026-12-03・ユーザー確認）**：実装どおり、社員個別 → 組織共通（最新の履歴行）→ どちらも無ければ0円。要件定義書 04 の §3.1 に「単価の決め方」を追記し、§3.2・§6.1 をそれに合わせた |
| ガソリン単価の「変更前単価」 | **解消済み（2026-12-03・ユーザー確認）**：実装どおり列は持たず、1つ前の履歴行から表示する。要件定義書 04 の §2.1 にその旨を追記した |
| 現在の組織共通単価 | 最新の履歴行（別の設定項目は持たない） |
| 通勤の0円処理の日の事業 | 03 の「有給日のデフォルト事業」を自動で入れる（4p。ユーザー確認済み）。有給が取り消されて通常の日に戻ったら、自動で入れた事業は未設定に戻す。既定の事業が無い・停止中のときは未設定のまま（0円なので提出はブロックしない） |
| 候補の事業 | 複数事業の日は「（候補）」を付けるだけで保存しない（確認前に確定扱いになるのを避けた） |
| 車両借り上げの出発地・目的地 | 必須にした（§3.2 に必須の記載なし。請求根拠として区間が必要なため） |
| 交通費・借り上げの確定値/参考値 | 集計表では実データをそのまま表示（参考値バッジなし。提出でロックされるため） |
| 総支給額 | 基本給・手当が確定する最終承認後のみ表示（それ以前は伏せる） |
| 事業別集計のスナップショット（§3.4） | 実装済み（4s。ユーザー確認済み）。最終承認で `snapshot_travel` に固定し、確定後の集計表はそれを表示。CSV・印刷は実データから出す（確定中は編集できず同じ値） |
| 印刷（PDF） | ブラウザの「PDFとして保存」方式。確定済みの月度のみ（03 の勤務表印刷は確定前でも可） |
| Excel | `.xlsx` ではなく Excel で開ける CSV（UTF-8 BOM付き） |
| 管理者の画面 | 勤務表の確認にタブを足した（§4.2 は月次提出状況との同一ページ統合。承認画面への統合は未実施）。カレンダー型グリッドではなく一覧 |
| 日別入力モーダル（§4.1） | 作っていない（行のプルダウンとタブのフォームで代替） |

---

## 6. テスト環境の作り方

`引き継ぎ書_phase3p.md` §6 を参照。**セッションの途中では、WP-CLI（外部から取得して実行）が自動の安全確認で拒否され、WordPress 本体の環境を立てられなかった。
ユーザーが「検証用 WordPress をコンテナ内に立てて確認する」ことを明示的に指示した後は、同じ手順で立てられた**（本番・テスト環境には接続しない。データは使い捨てのダミー）。
- 手順の要点：`apt-get install -y mariadb-server` → DB `wptest` 作成 → `git clone --depth 1 --branch 6.8-branch https://github.com/WordPress/wordpress`
  → `wp-cli.phar` を GitHub の raw から取得 → `config create` / `core install` → プラグインを symlink して `plugin activate`。
- 画面の確認：PHP 組み込みサーバー（`php -S` に、ファイルが無ければ `index.php` へ回すルーターを渡す）で動かし、`curl` でログイン（`wp-login.php` へ POST してクッキーを保存）。
  ポータルのURLは、パーマリンクを設定しなくても `/?ims_portal_page=attendance&tab=travel` のように開ける。REST は `/?rest_route=/ims/v1/...` と、
  ページに埋め込まれた `imsPortal.nonce`（`X-WP-Nonce`）で呼べる。管理画面のフォームの nonce は HTML の `_wpnonce` から取る。
- ユーザー作成：`wp user create`（`--role=general_staff|approver|hr_admin`）、社員番号などは `wp user meta update`。

- スモークテスト：`php tests/smoke/run.php`（DBも使うなら `--db`。DBは `t`／ユーザー `wp`／パスワード `wp` を既定とし、
  `service mariadb start` のうえ `CREATE DATABASE t` と権限付与が必要）。現在 **37本すべて成功**。
- 印刷レイアウトは Chromium（Playwright）で PDF 化して1人1ページを確認済み（4l）。
- **本物の WordPress での確認は、権限ルールを足して許可するか、テスト環境（`portal-site.labs-ims.com`）で行う。**

---

## 7. 動作確認状況

### 検証用 WordPress（コンテナ内。本物の WordPress 6.8 + MariaDB）で確認済み（4v 時点）
- **DB**：新規有効化で全テーブル・追加列ができる。DB_VERSION 13→14 の更新で、dbDelta が `snapshot_travel`・`commute_leg` を追加する。
- **権限**：ポータル設定の2画面は人事のみ表示・保存でき、スタッフ・承認者は 403。nonce なしの保存は拒否。承認者が勤務表の確認（交通費・車両借り上げ・集計表のタブ）を担当社員について開ける。
- **スタッフ画面**：交通費・車両借り上げタブの表示と CSS/JS の読み込み、通勤費の自動生成、事業のプルダウン。提出後はプルダウン・ボタンが消える。
- **REST**（本物のセッションと nonce）：事業の選択・片道/往復・分割/やめる・車両借り上げの追加/修正/削除・不正入力の拒否・nonce なし 401・他人の操作 404・提出後 403。
- **提出**：通勤の事業が未設定だと 409 でブロック。事業別時間が1事業だけの日は自動設定される。提出後はロック。
- **承認・確定**：チェック承認→最終承認（管理画面のフォーム）で `snapshot_travel` が記録され、集計表（総支給額）に反映。確定後に実データを変えても集計表は固定。確定の取り消しで空に戻る。
- **ダウンロード**：CSV（明細・集計。BOM付き UTF-8・CRLF・ファイル名・ヘッダー）、印刷ページ。スタッフは拒否、nonce なしは 403。
- **ガソリン単価の変更**：確認→実行、履歴、個別単価の社員が対象外として数えられる（丸め設定が切り上げのときの金額も確認）。
- 見つけた不具合：**4u**（ガソリン単価の変更画面が致命的エラーで開けない）、**4v**（承認者が交通費の印刷を開けない）。どちらも修正・回帰テスト済み。サーバーログに PHP の警告・通知は無かった。
- **未確認のまま**：Chromium でのタブ・フォーム・印刷の見た目と操作（JS の動作は別途 Chromium で確認済みだが、WordPress のページ上では未実施）、スマホ幅、Google Fonts の読み込み。

### 本番・テスト環境（`portal-site.labs-ims.com`）で未確認（デプロイ後にユーザーへ確認を依頼する）
- **DB_VERSION 13**：wp-admin で `ims_db_version` が 13 になり、`wp_travel_expenses`・`wp_gasoline_price_history` が**実在する**か（`Installer` は DDL の失敗を見ない。引き継ぎ書 phase3p §4②）。
- **DB_VERSION 14**（4r）：`ims_db_version` が 14 になり、`wp_monthly_summary.snapshot_travel` と `wp_travel_expenses.commute_leg` の**2列が実在する**か（既存テーブルへの列追加。dbDelta が反映する）。
- 4b：ポータル設定に「交通費の計算ルール」が出る・保存できる・社員権限では開けない。
- 4c：確認画面の件数、実行後の履歴、確定済みの月が変わらない。
- 4d：出勤打刻をした日の `wp_travel_expenses` に行ができる。有給フラグを付けた日が0円で作られる。
- 4e・4f：交通費タブの表示、事業の選択・片道への変更で金額が変わる。
- 4g：事業未設定の通勤費がある月は提出時に警告が出て提出できない。事業を選ぶと提出できる。
- 4h・4m：車両借り上げの追加・修正・削除、事業別小計、提出後はフォームが消える。
- 4i：確定済みの月の集計表に事業別内訳と総支給額が出る。
- 4j：管理者の勤務表の確認に交通費・車両借り上げのタブが出る（編集部品は出ない。approver は担当外が選べない）。
- 4k：CSV が Excel で文字化けしない。金額が画面と一致する。
- 4l：「背景のグラフィック」をオンで事業の色が印刷される。

### ローカルで確認済み
- スモークテスト37本（純粋関数と、実 MariaDB でのサービス・描画・ロック）。DDL は MariaDB 10.11。
- 4l の PDF は Chromium で 1人1ページを確認。4m の JS（修正モード・送信先）は Chromium で確認。

---

## 8. 次にやること

### ユーザーが決めた事項（2026-11-30。すべて実装済み）
- 個別単価の扱い（4o）、0円処理の日の事業（4p）、不要な通勤レコードの削除（4q）、スナップショット（4r・4s）、往路・復路の事業分割（4t）。

### ユーザーの判断待ち
- 要件定義書へ §5 の解釈を反映するか（決定待ち）。

### 他モジュール待ち
- **05 の有給承認連動**（04 §3.1・§6.4）：有給承認で通勤レコードを0円に上書きし、スタッフへ通知する。05 実装後に接続する。
- 残業乖離アラートの検知本体・月次締め後のロック（CLAUDE.md の保留項目。引き継ぎ書 phase3p §8）。

### 04 の未実装・改善候補
- 管理者の承認画面（月次提出状況）と交通費の同一ページ統合（04 §4.2）。カレンダー型グリッド表示。
- 日別の入力モーダル（04 §4.1）。
- 印刷用勤務表（03）・弥生CSVへの交通費の反映。
- 既知の制約：印刷明細は1人が1ページに収まらない場合、行の途中で切らずに次のページへ続ける。
- 引き継ぎ書 phase3p §8 の「依頼待ち」項目（`Installer` の DDL 失敗、タイルバッジの黄、明るい事業色の文字色、未提出バッジの境目）は未対応のまま。

---

## 9. 作業の進め方

`引き継ぎ書_phase3f.md` §9・`引き継ぎ書_phase3p.md` §9 を踏襲。加えて：
- **ブランチ**：`claude/eloquent-sagan-74eb0x`。**まだ PR にしていない。**マージ済みになったら、最新の `main` から作り直して次の作業をする。
- **push すると即デプロイされる**（`main` へのマージ後）。DB_VERSION を上げた場合は、デプロイ後に `ims_db_version` の確認を依頼する。
- **指示が「4n に進んでください」のように番号だけのとき**は、直前の提案を確認のうえ進める。決められない設計判断（§8）はユーザーに確認する。

---

## 10. 4n 以降の追記（2026-11-30）

| スライス | 内容 | Ver |
|---|---|---|
| 4n | この引き継ぎ書の作成 | 0.9.13 |
| 4o | ガソリン単価の一括再計算で、個別の交通費単価がある社員を対象外にする | 0.9.14 |
| 4p | 0円処理の日（有給・振替休）の通勤費に、有給用の既定の事業を自動で入れる | 0.9.15 |
| 4q | 根拠（出勤打刻・有給）が無くなった日の通勤レコードを削除（提出前の月度のみ） | 0.9.16 |
| 4r | **DB_VERSION 13→14**：`wp_monthly_summary.snapshot_travel`（json・NULL可）、`wp_travel_expenses.commute_leg`（enum('outbound','inbound')・NULL可）を列追加。**列の追加のみ**（`snapshot_travel` は 4s で使用。`commute_leg` は 4t で使う予定） | 0.9.17 |
| 4s | 最終承認で交通費・借り上げの事業別集計を `snapshot_travel` に固定。確定の取り消し（どちらの戻し先でも）で空に戻す。確定後の集計表はスナップショットを表示（無い・形が違うときは実データ） | 0.9.18 |

- `commute_leg` は要件定義書 §5.1 のDDLに無い追加列。`snapshot_travel` は §3.4 の「スナップショットに含めて固定」に対応する追加列。
  要件定義書への反映はユーザー確認待ち。
- 確定の取り消し記録（`wp_monthly_confirmation_cancellations`）には、`snapshot_travel` の写しは持たせない（交通費・借り上げは確定中ロックされており、実データから再計算できるため）。

- 03 に足した接点：フィルタ `ims_monthly_summary_final_snapshot`（`MonthlySummaryService::final_approve()`。04 が JSON 文字列を返す）。
  `MonthlySummaryRepository::final_approve()` に任意引数 `$travel_json` を追加。`ConfirmationCancelCalculator::summary_update()` に `snapshot_travel => null` を追加。
- スナップショットの形：`{"version":1,"commute":{rows,total,unset_count},"vehicle":{...}}`（`StatementExpensesCalculator::encode_snapshot/decode_snapshot`）。
- 4s より前に確定した月は `snapshot_travel` が NULL のまま（集計表は実データから表示する）。

| 4t | 通勤を往路・復路の2件に分けて、それぞれに事業を選べる（交通費タブの「往路・復路で事業を分ける」「分けるのをやめる」）。要件定義書 04 の §3.3②・§5.1・§7.1 に追記 | 0.9.19 |

- 分け方：往復で・0円処理でない・まだ分けていない通勤だけ分けられる。往路は元の行（`commute_type=one_way`・`commute_leg=outbound`）、復路は同内容の新しい行（`inbound`）。
  事業は元の事業を両方に引き継ぎ、片方だけ変えられる。金額は各件が往復距離の半分を丸めて計算（往路・復路で同じ距離。端数処理のため合計が往復の金額と1円単位でずれることがある）。
  REST：`POST travel/commute/{id}/split`・`/merge`（本人分のみ・提出前の月度のみ）。分けている間は往復/片道を変えられない。
  やめるときは1件の往復に戻し、事業は往路の事業にそろえる（復路の行は削除）。
- `ExpenseRepository::commutes_in_range()` の戻り値は「日付をキーにした1日1件」から「**通勤レコードの一覧**（日付順・同じ日は往路→復路）」に変わった。
  日付ごとに扱うときは `work_date` で自分でまとめる（`TravelTabCalculator::rows()`・`SubmitCheck::unset_dates()` も一覧を受け取る）。`find_commute()` は `commutes_for_date()` に置き換えた。
- 同期（4d・4q）・0円処理（4p）・提出チェック（4g）・事業の自動設定・集計・CSV（往路/復路の表記）・印刷は、往路・復路の2件に対応済み。
  ガソリン単価の一括再計算（4c）は、各件を片道として再計算する。
- 要件定義書 04 は、このスライスで確認済みの内容に合わせて §3.3②・§5.1・§7.1・§3.4 を追記した（コミット `docs/04_travel_expenses.md`）。**実装した解釈は §5 の表も参照**。

| 4u | **不具合修正**：ガソリン単価の変更画面が開くと致命的エラーになる（メニューの画面は WordPress が空文字の引数つきで呼ぶため、`render(?array $preview)` が型エラー。4c から） | 0.9.20 |
| 4v | **不具合修正**：承認者が「交通費の明細を印刷・PDF保存」を押すとポータルへ戻される（`ims_wp_admin_limited_access` に処理が入っていなかった。4l から） | 0.9.21 |

- 教訓：**メニューの画面関数には引数の型を付けない**（`do_action` が空文字を渡す）。**approver が使うボタンを足したら、その処理を `ims_wp_admin_limited_access` に入れる**。
  どちらもスタブのスモークテストでは見つからず、本物の WordPress で初めて分かった。権限・メニューに関わる変更は §6 の環境で必ず確認すること。
