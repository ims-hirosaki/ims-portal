# スモークテスト

WordPress 無しで動く、判定ロジック・画面描画のスモークテスト（CLAUDE.md「完了前に必ずやること」2.）。

```bash
php tests/smoke/run.php          # DB不要のテストだけ
php tests/smoke/run.php --db     # MariaDB/MySQL を使うテストも（db/setup.php がテーブルを作り直す）
php tests/smoke/weekly_overtime_test.php   # 1本だけ実行
```

- 1ファイル＝1テスト。WordPress の関数・他クラスはファイルの中でスタブにしている。成功すると最後に `ALL PASS` を出し、終了コード0。
- `db/` のテストは本物の MariaDB/MySQL に接続する（`db/miniwpdb.php` が最小限の `$wpdb` 互換）。
  接続先は環境変数 `IMS_TEST_DB_HOST` / `IMS_TEST_DB_USER` / `IMS_TEST_DB_PASS` / `IMS_TEST_DB_NAME`（既定 `localhost` / `wp` / `wp` / `t`）。
  **テーブルを DROP して作り直すので、本番や共有のDBを指定しないこと。**
- `tests/` はデプロイ（FTP）でサーバーにも置かれる（`.github/` の除外設定は変えられないため）。
  そのため、すべてのファイルは先頭で「コマンドライン以外なら何もせず終了」し、`tests/.htaccess` で Web からのアクセスを拒否している。
  **新しいテストを足すときも、必ず先頭にこの2行を入れること。**
- MariaDB と本物の WordPress で確認する手順は `docs/引き継ぎ書_phase3q.md` §6。

## テスト一覧
| ファイル | 対象 |
|---|---|
| `salary_snapshot_test.php` | 3g 給与スナップショット（`SalarySnapshotCalculator`） |
| `weekly_overtime_test.php` | 3h 週次法定外残業（`WeeklyOvertimeCalculator`・`MonthlySummaryCalculator::aggregate()`） |
| `work_days_test.php` | 出勤日数（`MonthlySummaryCalculator::is_work_day()`） |
| `yayoi_csv_builder_test.php` / `yayoi_csv_export_test.php` | 3i 弥生CSV |
| `admin_attendance_grid_test.php` | 3j 勤務表の確認（権限・色分け・タブ・取り消し履歴） |
| `attendance_print_test.php` | 3k 印刷用勤務表（事業別明細・権限） |
| `monthly_statement_test.php` / `staff_tabs_test.php` | 3l 集計表タブ。5ab-4 最終承認前の月次集計は今の日別から計算（A55）。5z-8 ほかのモジュールが足すタブ（`ims_attendance_extra_tabs`。組み込みのタブは上書きできない） |
| `submission_reminder_test.php` / `dashboard_tile_test.php` / `tile_badge_test.php` | 3m・3p-3 タイルと未提出バッジ |
| `confirmation_cancel_settings_test.php` / `db/confirmation_cancel_test.php` / `db/confirmation_cancel_ui_test.php` | 3n 確定の取り消し |
| `rejection_comment_test.php` | 4al 差し戻し理由は差し戻し中だけ表示（`MonthlySummaryCalculator::visible_rejection_comment()`・`status_summary()`） |
| `admin_access_policy_test.php` | 3p-1 wp-admin の限定開放（`AdminAccessPolicy`） |
| `admin_menu_cleaner_test.php` | 5r wp-admin の業務に関係ないメニューを隠す（`AdminMenuCleaner`） |
| `punch_csv_calculator_test.php` | 5s-1 テスト用の勤怠CSV取り込みの判定（`PunchCsvCalculator`）。5y-16 退勤が今より後の行はエラー（A43） |
| `travel_expense_calculator_test.php` | 4a 交通費・車両借り上げの金額計算（`ExpenseCalculator`） |
| `travel_calc_settings_test.php` | 4b 距離の丸め設定の保存（`CalcSettings`） |
| `gasoline_price_calculator_test.php` | 4c ガソリン単価変更の入力チェックと再計算の計画（`GasolinePriceCalculator`） |
| `db/gasoline_price_test.php` | 4c 一括再計算（実DB）：確定月は不変・履歴の追記・失敗時は全体ロールバック |
| `commute_planner_test.php` | 4d 通勤費の自動生成の判定（`CommutePlanner`） |
| `db/commute_service_test.php` | 4d 通勤費の自動生成（実DB）：作成・べき等・勤怠フラグ連動・提出後ロック・編集を上書きしない・5ab-2 同じ社員×日の処理は1つずつ（A25） |
| `travel_tab_calculator_test.php` | 4e 交通費タブの表示データ（`TravelTabCalculator`）。5y-17 事業未設定の日数で0円の日を数えない（A45） |
| `db/travel_tab_view_test.php` | 4e 交通費タブの描画（実DB）：行・事業の色・未設定の警告・0円ラベル・集計・提出済みは作り足さない |
| `commute_edit_test.php` | 4f 事業のサジェストと通勤レコード編集の入力チェック（`BusinessSuggester`・`CommuteEditCalculator`） |
| `db/commute_edit_service_test.php` | 4f 通勤レコードの編集（実DB）：保存・他人/提出済みの拒否・事業の自動設定 |
| `db/submit_check_test.php` | 4g 月次提出時の交通費チェック（実DB。03の提出処理まで通す）：未設定でブロック・自動設定・0円処理は対象外・提出後はロック |
| `vehicle_rental_test.php` | 4h 車両借り上げの入力チェック・金額・タブの表示データ（`VehicleRentalCalculator`・`VehicleTabCalculator`） |
| `db/vehicle_rental_service_test.php` | 4h 車両借り上げ（実DB）：追加・削除・ロック・他人の分は触れない・タブの描画 |
| `statement_expenses_test.php` / `db/statement_expenses_db_test.php` | 4i 集計表タブ用の事業別内訳（`StatementExpensesCalculator`・`StatementExpenses`） |
| `db/admin_travel_tabs_test.php` | 4j 管理者の確認画面の交通費・車両借り上げ（実DB）：読み取り専用・何も書き込まない・編集部品が出ない |
| `travel_csv_builder_test.php` | 4k 交通費CSVの行の組み立て（`TravelCsvBuilder`。Excelの数式の無害化・BOM・集計） |
| `db/travel_csv_export_test.php` | 4k 交通費CSVの出力対象（実DB）：確定済みだけ・社員番号順・期間内だけ |
| `db/travel_print_test.php` | 4l 印刷用の交通費・車両借り上げ明細（実DB）：確定済みだけ・1人1ページ・事業の色・集計・エスケープ |
| `db/schema_v14_test.php` | 4r DB_VERSION 14（実DB）：列の追加（snapshot_travel・commute_leg）が通り、旧テーブルへの追加でも既存の行が残る |
| `db/travel_snapshot_test.php` | 4s 事業別集計のスナップショット（実DB）：最終承認で固定・確定後は固定値・取り消しで空に戻る（03の最終承認・取り消しまで通す） |
| `db/commute_split_test.php` | 4t 往路・復路の事業分割（実DB）：分ける・やめる・事業の選択・同期（0円処理・削除）・提出チェック・ロック |
| `admin_page_callbacks_test.php` | 4u 実機で見つけた不具合の回帰：メニューの画面は WordPress が空文字の引数つきで呼ぶ（型エラーにならない。5d の承認ルート設定・5e の稟議の設定も対象） |
| `travel_print_access_test.php` | 4v 実機で見つけた不具合の回帰：approver が交通費の印刷（1人分）を開ける（wp-admin の限定開放） |
| `approval_type_catalog_test.php` | 5b 申請種別の初期6種別と、初期登録で足りない分の判定（`ApprovalTypeCatalog`） |
| `db/approval_schema_test.php` | 5b DB_VERSION 15（実DB）：05 の5表の型・キー、初期6種別の登録がべき等で人事の変更を上書きしない（`Schema`・`Seeder`） |
| `approval_route_resolver_test.php` | 5c 提出時点の承認者の並び（`ApprovalRouteResolver`）：未設定・退職・ルート無しは提出させない、本人のステップは飛ばす、記録の読み戻し |
| `approval_state_machine_test.php` | 5c 稟議のステータス遷移と操作の権限（`ApprovalStateMachine`）：現在の承認者だけ・自己承認不可・コメント必須・取り下げ・管理者取消 |
| `approval_route_edit_test.php` | 5d 承認ルート設定の入力チェック（`RouteEditCalculator`）：番号の振り直し・指名の必須・指名できない人・上限 |
| `db/approval_route_repository_test.php` | 5d 承認ルートの保存（実DB。`RouteRepository`）：入れ直し・有効/無効・他の種別に触れない・失敗時は元のまま |
| `approval_type_edit_test.php` | 5e 申請種別の管理の入力チェック（`TypeEditCalculator`）と追加した種別のコード（`ApprovalTypeCatalog::next_custom_code()`） |
| `db/approval_type_repository_test.php` | 5e 申請種別の保存・追加（実DB。`TypeRepository`）：並び順・名前・有効/無効、追加は末尾に custom_N、失敗時は元のまま |
| `approval_form_definition_test.php` | 5f-1 申請種別ごとの入力項目と入力チェック（`ApprovalFormDefinition`）：前後1年・半日/時間休は1日・日をまたぐ残業・金額・下書きは形式だけ・5m-1 経費精算（領収書は必須・画面から送られた保存先は使わない） |
| `approval_history_presenter_test.php` | 5g 申請履歴の表示（`ApprovalHistoryPresenter`）：要約・入力内容・承認ルートの進み具合・ログの表示名（再提出）・件数バッジ・5m-1 経費精算の要約と領収書の行 |
| `approval_review_calculator_test.php` | 5h 承認者向け画面の判定（`ApprovalReviewCalculator`）：承認待ちの絞り込み・詳細を見てよい人・承認後に誰へ回るか |
| `approval_notification_test.php` | 5i 通知の判定（`ApprovalNotifySettings`・`ApprovalNotificationBuilder`）：通知先の選び方・URL の検証・保存内容・本文（5l-3 管理者取消を含む）。5ab-9 利用者の入力が Chat の特別な書き方にならない（A34） |
| `db/remote_commute_test.php` | 5ac-2 在宅の日の通勤費（実DB）：在宅を選ぶと0円・戻すと元の金額・半日休との組み合わせ・提出後は変えられない |
| `remote_allowance_test.php` | 5ac-3 在宅ワーク手当の日額（入力の検査・月度ごとの日額・今後の日額）。5ac-4 手当の計算（`RemoteAllowanceCalculator`。最終承認での固定は `db/final_approve_totals_test.php`、集計表は `monthly_statement_test.php`） |
| `remote_work_test.php` | 5ac-1 在宅の区分（選べる区分・勤怠フラグとの読み替え・日数。`RemoteWorkCalculator`） |
| `travel_condition_test.php` | 5ab-12 社員の単価・通勤距離を日ごとに決める判定と、明細1件の計算し直し（`TravelConditionCalculator`・`TravelConditionPlanner`。A12） |
| `db/travel_condition_test.php` | 5ab-12 単価・距離の変更後の計算し直し（実DB。使い始める日・提出済みの月・片道・有給・借り上げ・共通単価の変更。A12） |
| `submission_period_rule_test.php` | 5ab-11 対象期間が終わるまで提出できない判定（最終日の退勤後・休み・夜勤。`SubmissionPeriodRule`。A53） |
| `db/submission_period_test.php` | 5ab-11 同じ判定を実DBの打刻で確認（提出処理まで。A53） |
| `monthly_submissions_scope_test.php` | 5ab-10 月次提出状況の一覧に出す社員の範囲（承認者は担当する社員と本人だけ、人事以上は全員。A35） |
| `chat_text_test.php` | 5ab-9 利用者の入力を Google Chat の特別な書き方にしない置き換え（`ChatText`。A34） |
| `db/approval_draft_test.php` | 5f-1 下書きの保存・更新・削除（実DB。`ApprovalService`・`ApprovalRepository`）：本人だけ・下書きだけ・システムの記録は消さない・紐付けられる出張申請 |
| `db/approval_submit_test.php` | 5f-2 提出（5g で提出ログ）（実DB。`ApprovalService::submit`・`ApprovalRepository::submit`）：必須チェック・提出時点の承認者の固定・本人のステップは飛ばす・下書きだけ・本人だけ・失敗時は何も残さない |
| `db/approval_history_test.php` | 5g 申請履歴（実DB）：差し戻しの再提出（ステップ1から・承認者を決め直す・種類は変えない）・取り下げ（審査中・差し戻しだけ・ログと一緒に）・履歴の読み出し |
| `db/approval_decide_test.php` | 5h 決裁（実DB。`ApprovalService::decide`・`ApprovalRepository::apply_decision`）：現在の承認者だけ・差し戻し／却下はコメント必須・同時操作の防止・決裁完了の連動が失敗したら全部戻す・件数。5ab-7 画面を開いたあとに再提出されていたら止める（A31） |
| `db/approval_notifier_test.php` | 5i・5l-3 通知（実DB・送信は差し替え）：提出・承認・決裁完了・差し戻し・却下・管理者取消の宛先とルーム／未設定なら送らない／送信で例外が起きても業務処理は止めない |
| `holiday_calendar_test.php` | 5j-1 休日の設定（`HolidayCalendar`・`HolidaySettings`）：法定休日・所定休日の判定、社員ごとの所定休日 |
| `paid_leave_check_test.php` | 5j-2・5j-3 有給と勤怠の判定（`PaidLeaveCheck`）：法定休日・提出済みの月度・決裁前の有給・別の勤怠フラグのメッセージ、区分→勤怠フラグ、元に戻す記録、5l-2 取消の計画（決裁後の書き換えを見つける）とメッセージ、5z-9 申請→09 の取得の形（全日は毎日・半日・時間休の切り上げ）、5ab-1 同じ日の有給の二重申請のメッセージ（A26） |
| `db/paid_leave_guard_test.php` | 5j-2 有給と勤怠の食い違いの防止（実DB。`PaidLeaveGuard`）：法定休日・提出済みの月度は申請不可／決裁前の有給・残業・遅刻早退がある月度は勤怠を提出不可（5k）／承認待ち画面の注意／5ab-1 本人のほかの有給と重なる申請は不可（A26） |
| `db/db_transaction_test.php` | 5j-3 入れ子にできるトランザクション（実DB。`DbTransaction`）：内側は開始・確定しない／内側の失敗で外側も戻る |
| `db/paid_leave_linkage_test.php` | 5j-3 有給の決裁完了で勤怠に反映（実DB。`PaidLeaveGuard::filter_confirm_linkage`）：区分ごとのフラグ・全日・元に戻す記録／別のフラグ・法定休日・提出済みは決裁させない／途中の失敗で全部戻る |
| `attendance_record_calculator_test.php` | 5k 遅刻・早退／残業の記録の計算（`AttendanceRecordCalculator`）：残業の分・同じ日の合計・メモの追記と削除・元に戻す記録・5l-2 取消で残業を引く |
| `db/attendance_record_linkage_test.php` | 5k 遅刻・早退／残業の決裁完了で勤怠に記録（実DB。`AttendanceRecordLinkage`）：行が無ければ作る・労働時間は触らない・提出済みの月度は申請も決裁も不可・失敗したら全部戻る |
| `approval_admin_presenter_test.php` | 5l-1 稟議管理画面の表示（`ApprovalAdminPresenter`）：フィルタの整え方・今月の範囲・勤怠への反映内容の文・5l-2 取消で戻す内容 |
| `db/approval_admin_search_test.php` | 5l-1 稟議管理画面の一覧・サマリー（実DB。`ApprovalRepository::admin_search`・`admin_summary`）：下書きは出さない・種類／ステータス／申請者／対象期間で絞る・ページ送り |
| `db/approval_cancel_test.php` | 5l-2 管理者取消と勤怠の巻き戻し（実DB。`ApprovalRepository::apply_cancel`・取消フィルタ）：有給のフラグと自動割り当てを戻す・残業は自分の分だけ引く・遅刻のメモは自分の行だけ消す／提出済みの月度・決裁後の書き換えは取り消させない／途中の失敗で全部戻る |
| `receipt_rules_test.php` | 5m-1 経費精算の領収書の判定（`ReceiptRules`）：ファイルの名前・保存先の形（../ を通さない）・形式は中身で判定・大きさの上限・表示するファイル名・開いてよい人 |
| `expense_claim_calculator_test.php` | 5m-2 事業別経費の記録（`ExpenseClaimCalculator`）：対象は経費精算・出張手当だけ・月度を決める日（発生日／対象期間の終了日）・読めない入力は止める・元に戻す記録 |
| `db/expense_claim_linkage_test.php` | 5m-2 決裁完了で事業別経費に記録・管理者取消で「取消」の印（実DB。`ExpenseClaimLinkage`）：締め日で月度が変わる・失敗したら行も残らない・取消は行を消さず is_cancelled = 1・取消済みの行なら止める |
| `overtime_divergence_calculator_test.php` | 5n 残業申請の予定終了と実際の退勤打刻のずれ（`OvertimeDivergenceCalculator`）：日をまたぐ予定・最後の退勤・ずれの分（秒は切り捨て）と表示・しきい値ちょうどは「ずれあり」・早く帰った場合も対象 |
| `db/overtime_divergence_test.php` | 5n 残業申請ごとの退勤打刻のずれ（実DB。`OvertimeDivergence`）：取り消した打刻は見ない・日をまたいだ退勤も勤務日で探す・残業以外は含めない・しきい値は打刻設定 |
| `db/overtime_divergence_alert_test.php` | 5n-2 退勤打刻のときの残業時間のずれのアラート（実DB。`OvertimeDivergenceAlert`）：決裁完了の残業だけ・しきい値・同じ日に2件なら遅い予定で比べる・日をまたぐ予定・宛先は申請者と承認者全員・通知先は打刻設定→稟議の通知先・送れなくても記録・例外は打刻に返さない |
| `approval_dashboard_calculator_test.php` | 5o-1・5o-2 ダッシュボードの稟議の件数とバッジ（`ApprovalDashboardCalculator`）：🔔の数は合計・タイルは差し戻しなら朱／承認待ちだけなら金・ステータスカードの行（スタッフには承認待ちの行を出さない）・承認待ち一覧は8件まで（ほか N 件） |
| `db/approval_dashboard_test.php` | 5o-1・5o-2 ダッシュボードへの稟議の寄与（実DB。`ApprovalDashboard`）：承認待ちは現在のステップの承認者だけ・差し戻しは本人の分・summary と🔔の数・タイル・退職者には出さない・承認者にだけ承認待ち一覧（他のモジュールのウィジェットは残す） |
| `paid_leave_travel_notice_calculator_test.php` | 5o-3 有給で通勤交通費を0円にしたお知らせ（`PaidLeaveTravelNoticeCalculator`）：本文（古い順・6日以上は「ほか N 日」）・同じ申請はまとめる・上限20件・消す・壊れた保存値 |
| `db/paid_leave_travel_notice_test.php` | 5o-3 有給で通勤交通費を0円にしたお知らせ（実DB。`PaidLeaveTravelNotice`）：決裁の連動の間だけ集める・最終承認で本人に足す・決裁が戻ったら残らない・途中の承認では足さない・管理者取消と「確認しました」で消す |
| `badge_response_test.php` | 5p ヘッダーの🔔（`SummaryAggregator::badge_response`）：件数は合計・開く画面は件数のあるキーのうち order の小さいもの・0件なら開く画面なし・壊れた寄与は無視 |
| `db/approval_receipt_test.php` | 5m-1 経費精算の領収書（実DB。`ApprovalService`・`ReceiptStore`）：アップロードした本人だけが付けられる・付けたら使い回せない・差し替え・再提出では付いているものを使える・上限の設定。5ab-8 下書きから外れたファイルだけ消す・提出したものは消さない・1日1回の掃除・未提出の数の上限（A33） |
| `csv_account_guard_test.php` | 5y-1 社員CSVの取り込みで、システム管理者のアカウントはシステム管理者以外が変更できない（`CsvAccountGuard`。修正管理表 A1）。5ab-3 ほかの人のメールアドレスの行は取り込まない（A28） |
| `account_change_log_test.php` | 5y-2 ログイン情報（メールアドレス・認証方式）の変更履歴の判定・追記・表示文（`AccountChangeLog`。修正管理表 A1） |
| `account_protection_test.php` | 5y-4 システム管理者のアカウントはシステム管理者以外が編集・削除・権限変更できない／人事が選べる権限グループ／新規追加の権限グループの初期値（5y-5）（`AccountProtectionRules`。修正管理表 A2） |
| `daily_metrics_to_save_test.php` | 5y-6 打刻を取り消して出勤・退勤が欠けた日は、保存済みの労働時間を空にする（`AttendanceFlagCalculator::metrics_to_save`。修正管理表 A3） |
| `punch_submission_lock_test.php` | 5y-7 提出済みの月は、スタッフ本人は打刻の修正・追加・取り消しができない／5y-8 人事・管理者は確認を経て直せる（`PunchService::submission_lock`。修正管理表 A5）。5y-15 打刻画面の「修正」「追加」ボタンを出すか（`month_allows_row_actions`。A40） |
| `db/final_approve_totals_test.php` | 5y-9 最終承認のときに月の合計を計算し直す（実DB。提出後に直した分が入る・確定の取り消し後の再承認でも計算し直す・差し戻しでは書き換えない。修正管理表 A4） |
| `punch_datetime_range_test.php` | 5y-10 打刻の修正・追加で入れられる日時（対象日 0:00〜翌日 12:00、かつ今より前。`PunchDatetimeRange`。修正管理表 A6） |
| `deferred_profile_save_test.php` | 5y-12 社員編集画面の業務項目は、エラーが無いときだけ保存する（`DeferredProfileSave`。修正管理表 A7） |
| `db/open_shift_voided_test.php` | 5y-13 日をまたぐ勤務の判定（`Repository::open_shift`）で、取り消した打刻を数えない（実DB。修正管理表 A19） |
| `db/correct_voided_punch_test.php` | 5y-14 取り消した打刻は修正できない（実DB。`PunchService::correct_punch`。修正管理表 A38） |
| `salary_cycle_change_test.php` | 5y-19 年月は 01〜12 だけ受け付ける（`is_valid_year_month`）／締め日の変更は、提出済み・チェック済みの月があれば確認が要る（`SalaryCycleSettings::closing_change_block`。修正管理表 A37） |
| `google_domain_test.php` | 5y-20 Google ログインの許可ドメインの判定（`GoogleDomain`。ログイン・社員編集・CSV で共通。修正管理表 A49）。5ab-6 会社のドメイン（hd）の照合（A30） |
| `oauth_state_test.php` | 5ab-6 Google ログインを始めたブラウザとの照合（`OAuthState`。01 §3.1・A30） |
| `retirement_guard_test.php` | 5y-27 自分自身・在籍中の最後のシステム管理者は退職にできない（`RetirementGuard`。社員編集・CSV・退職処理ボタンで共通。修正管理表 A8） |
| `launcher_scheme_rule_test.php` | 5y-28 外部ツールランチャーの起動URLは、許可したアプリの形式だけ（`LauncherSchemeRule`。保存とダッシュボードの表示で共通。修正管理表 A9） |
| `employment_status_transition_test.php` | 5y-29 在籍状況が変わるときの退職処理・復職処理の判定（`EmploymentStatusTransition`。社員編集・CSV で共通。修正管理表 A10） |
| `console_work_date_test.php` | 5y-30 日付の切り替え時刻より前の深夜、前日が退勤済みなら打刻画面は今日を出す（`PunchService::decide_console_date`。修正管理表 A18） |
| `chat_notifier_retry_test.php` | 5y-31 Google Chat の再送予約に URL を入れず、目印から再送の直前に設定を取り直す（`ChatNotifier`・`ChatRetryTarget`。修正管理表 A20）。`db/approval_notifier_test.php`・`db/overtime_divergence_alert_test.php` にも目印と取り直しの確認を追加 |
| `linkage_failure_test.php` | 5y-32 決裁の連動・取消の巻き戻しに失敗したときの記録の形・エラーログの1行・人事／管理者向け Chat の文面（`LinkageFailure`・`ApprovalNotificationBuilder::linkage_failed`。修正管理表 A21）。`db/approval_decide_test.php`・`db/approval_cancel_test.php`・`db/approval_notifier_test.php` にも記録が残る・お知らせが1回出ることの確認を追加 |
| `hourly_leave_rule_test.php` | 5y-33 時間休は1時間単位・所定労働時間より短く（`HourlyLeaveRule`・有給休暇申請の入力チェック。修正管理表 A22）。`approval_form_definition_test.php` の時間休の例を1時間単位に直し、2時間30分が通らないことの確認を追加 |
| `db/admin_add_punch_test.php` | 5y-34 人事・管理者が社員を指定して打刻を追加する（実DB。`PunchService::add_punch_for_employee`。修正管理表 A24）：修正許可が「禁止」でも追加できる・修正履歴の修正者は操作した人・同じ規則で断る（重複・範囲・理由）・人事未満やポータルを使わない人は不可・本人の追加はこれまでどおり |
| `employment_terms_rule_test.php` | 5z-1 入社日・退職日・週／年間の所定労働日数の入力ルール（`EmploymentTermsRule`。日付の形・範囲・退職日が入社日より前は不可・CSV は空欄を今の値で補う）と、社員CSVの R〜U 列（`CsvSchema`・`CsvImporter::terms_raw`。09 §3.2） |
| `paid_leave_settings_test.php` | 5z-2 有給の設定（`PaidLeaveSettings`。09 §3.1）：初期値（全員そろえる・4月1日・9か月後）・壊れた値は初期値・ない日付（4月31日・2月29日）や範囲外は保存しない |
| `paid_leave_calculators_test.php` | 5z-3 有給の計算（09 §4）：付与日の並び（全員そろえる・入社日ごと・月末）・付与日数（通常・比例付与・年間日数）・勤怠の行から取得・残日数（繰越分から使う・2年で消える・マイナスは次の付与から差し引く・退職）・年5日（重なる期間は月数÷12×5日を切り上げ）・時間休の年間上限 |
| `paid_leave_opening_import_test.php` | 5z-4 移行時の残日数の CSV（`OpeningImportCalculator`。09 §5.4）：見出し・有効期限の初期値（2年）・付与日は管理を始めた日以前・切れている分は不可・0.5 刻み・重複（ファイル内／取り込み済み） |
| `db/paid_leave_grant_repository_test.php` | 5z-4 付与の記録（実DB。`GrantRepository`）：移行時の残日数をまとめて保存・取り込み済みの判定（取り消しは除く）・途中で失敗したら1件も残さない。5z-6 追加付与の保存・取消（別の社員の付与は取り消せない・2回目は取り消せない）・取り消していない件数。5z-7 法定の付与をまとめて保存（根拠の列・付与しなかった0日の記録）・同じ日に済んでいれば（移行時の残日数も）まとめて取りやめる・取り消したら入れ直せる |
| `paid_leave_status_test.php` | 5z-5 社員1人の有給の状況（`EmployeeLeaveStatus`）：残日数・先の予定・いちばん近い有効期限・前回の付与（取り消しは飛ばす）・年5日の状態（お知らせ／期限切れは1年で色から外す）・時間休の残り、と CSV（`LedgerCsvBuilder`。一覧・管理簿の並び・取り消しの備考・先の予定・5z-10 申請番号・BOM／CRLF） |
| `db/paid_leave_status_repository_test.php` | 5z-5 有給の一覧の読み出し（実DB）：複数の社員の付与をまとめて読む（`GrantRepository::for_users`）・有給系の勤怠フラグの日だけを管理を始めた日から読む（`LeaveUsageRepository`） |
| `paid_leave_grant_edit_test.php` | 5z-6 付与の取消・会社独自の追加付与の入力ルール（`GrantEditRule`。09 §5.5）：付与日は管理を始めた日以降・1年先まで・0.5 刻み・有効期限は2年以内・名目と理由は必須、と管理を始めた日は付与があれば変えられない（§3.1） |
| `paid_leave_due_grant_test.php` | 5z-7 付与の確認（`DueGrantCalculator`。09 §5.3）：30日前から出す・済んだもの（0日の記録・移行時の残日数）は出さない／取り消したら出る・管理を始めた日より前と退職日より後は出さない・未登録・比例付与・48日未満・出勤率を確かめる期間・日数を変えたら理由・付与しない理由・保存する行・勤続の月数 |
| `paid_leave_staff_summary_test.php` | 5z-8 本人の有給タブの中身（`StaffLeaveSummary`。09 §5.1）：残日数・先の予定・有効期限・次の付与（見込み／確認待ち・退職日より後は出さない）・年5日・時間休・履歴（新しい順・取り消しは出さない・付与なし）・管理前、とタイルのバッジ（グレー／お知らせ中とマイナスは金／付与が無い人は出さない） |
| `paid_leave_request_test.php` | 5z-9 有給休暇の申請と残日数（`LeaveRequestCalculator`。09 §6）：申請後の残り・申請中も引く・足りない分（今回の申請の分まで・有効期限切れを見込む・退職日の後）・時間休の年間上限（ちょうど上限・申請中も数える・基準日で数え直し）・申請画面の「いま申請できる残り」 |
| `paid_leave_notice_test.php` | 5z-11 ダッシュボードのお知らせ（`LeaveNoticeCalculator`。09 §5.7）：有効期限の1か月前から期限の日まで・先の予定も使ったとして数える・使い切るなら出さない・取り消し／退職日より後は出さない、年5日（お知らせの時期・予定で届くか）、退職後は出さない、人事の付与待ちの人数 |
| `db/paid_leave_request_guard_test.php` | 5z-9 05 と 09 のつながり（実DB。`PaidLeaveGuard` → `PaidLeaveRequestService` → `ims_paid_leave_pending`）：管理前は何もしない・申請中の分（下書きは入れない・再提出の自分は除く）・提出時と決裁時の時間休の上限・決裁詳細の注意・残日数が足りない注意（申請者向け／承認者向け）・5z-10 取得の一覧の申請番号（決裁済みだけ・社員ごと・日付ごと） |
| `login_return_test.php` | 5ab-5 ログイン後の戻り先と、ログイン画面に出す理由（`LoginReturn`。00 §4.1・A29）：同じサイトの /portal/ 配下だけ・別サイト／外へ出る書き方／ログイン画面は使わない |
| `punch_default_times_test.php` | 5aa-1・5aa-2 打刻の「追加」画面の時刻の初期値（`PunchDefaultTimes`。02 §3.4）：日勤・夜勤（翌日扱い）・翌日の上限・時刻の順番・空欄・壊れた値・未保存なら全員共通の初期値 |
