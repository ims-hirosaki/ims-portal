<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員（WordPressユーザー）の業務属性の読み書きと検証（01_user_management.md §3.3〜3.4）。
 *
 * ・基本属性は wp_usermeta に保存する（Support\UserRepository は横断参照用の薄い読取
 *   アクセサ。こちらは 01 モジュール内の書込・検証・履歴管理を担う）。
 * ・基本給は変更のたびに wp_salary_history に追記し、usermeta の base_salary を今日時点の有効値にそろえる。
 * ・手当金額は wp_user_allowances に適用開始日付きで追記する。
 * ・現在値はどちらも「取り消していない行のうち effective_date <= 本日 の最新1件」（CompensationHistoryCalculator）。
 * ・間違えて登録した行は物理削除せず、取り消しの印（voided_at）を付ける（5v-1）。
 */
final class EmployeeRepository
{
    /** usermeta に保存する基本属性のキー一覧 */
    public const ORG_KEYS = ['affiliation_id', 'department_id', 'position_id', 'job_type_id', 'employment_type_id'];

    public const EMPLOYMENT_STATUSES = ['在籍', '休職', '育児休業中', '出向', '退職'];

    // ── 一覧 ───────────────────────────────────────────────

    /**
     * 社員一覧（社員管理画面用）。退職者はデフォルト除外。
     * @return array<int, \WP_User>
     */
    public static function list_employees(bool $include_retired = false): array
    {
        $users = get_users([
            'orderby' => 'ID',
            'order'   => 'ASC',
            'number'  => -1,
        ]);

        if ($include_retired) {
            return $users;
        }

        return array_values(array_filter($users, static function (\WP_User $u): bool {
            return get_user_meta($u->ID, 'employment_status', true) !== '退職';
        }));
    }

    /**
     * 退職者のみの一覧（退職者一覧画面用）。退職処理日の新しい順。
     * @return array<int, \WP_User>
     */
    public static function list_retired(): array
    {
        $users = get_users(['number' => -1]);
        $retired = array_values(array_filter($users, static function (\WP_User $u): bool {
            return get_user_meta($u->ID, 'employment_status', true) === '退職';
        }));
        usort($retired, static function (\WP_User $a, \WP_User $b): int {
            return strcmp(
                (string) get_user_meta($b->ID, 'retired_at', true),
                (string) get_user_meta($a->ID, 'retired_at', true)
            );
        });
        return $retired;
    }

    /**
     * 退職処理（01_user_management.md §3.5 / §5.4）。
     *
     * ・物理削除はせず employment_status を「退職」にする。
     * ・退職処理日（retired_at）を記録する。
     * ・WordPress セッションを即時破棄する（全端末ログアウト）。
     * ・auth_type = password の場合はパスワードをランダムリセットする（再ログイン不可に）。
     *   google_sso は Google 側アカウント停止との二重ロックを推奨（Directory API は Tier3）。
     *
     * ※ AuthGuard / PasswordAuth / GoogleOAuth が employment_status=退職 を拒否するため、
     *   以後のログイン・ポータルアクセスは自動的に遮断される。
     */
    public static function retire(int $user_id, int $operator_id): void
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }
        update_user_meta($user_id, 'employment_status', '退職');
        if (get_user_meta($user_id, 'retired_at', true) === '') {
            update_user_meta($user_id, 'retired_at', current_time('Y-m-d'));
        }
        update_user_meta($user_id, 'retired_by', $operator_id);

        // 全セッション破棄（全端末から即時ログアウト）
        $manager = \WP_Session_Tokens::get_instance($user_id);
        $manager->destroy_all();

        // パスワード認証ユーザーはパスワードをランダム化（再ログイン不可）
        if (get_user_meta($user_id, 'auth_type', true) === 'password') {
            wp_set_password(wp_generate_password(24, true, true), $user_id);
        }
    }

    /**
     * 復職（再雇用）。employment_status を「在籍」に戻す。
     * ・退職処理日はクリアする。
     * ・password ユーザーはパスワードがランダム化されたままなので、別途リセットが必要
     *   （管理画面の「パスワードを再発行」等）。その旨は画面側で案内する。
     */
    public static function reinstate(int $user_id): void
    {
        update_user_meta($user_id, 'employment_status', '在籍');
        delete_user_meta($user_id, 'retired_at');
        delete_user_meta($user_id, 'retired_by');
    }

    public static function is_retired(int $user_id): bool
    {
        return get_user_meta($user_id, 'employment_status', true) === '退職';
    }

    /**
     * 在籍状況が $prev から $new に変わったときの退職処理・復職処理（A10）。
     * 社員編集画面と社員CSVの両方から呼ぶ。判定は EmploymentStatusTransition。
     * 在籍状況の値そのものは呼び出し側で保存済みでよい（ここでも $new に合わせ直す）。
     *
     * @return string EmploymentStatusTransition::NONE / RETIRE / REINSTATE
     */
    public static function apply_status_transition(int $user_id, string $prev, string $new, int $operator_id): string
    {
        $action = EmploymentStatusTransition::action($prev, $new);
        if ($action === EmploymentStatusTransition::RETIRE) {
            self::retire($user_id, $operator_id);
        } elseif ($action === EmploymentStatusTransition::REINSTATE) {
            self::reinstate($user_id);
            // reinstate は status を「在籍」に固定するため、選択値が休職等の場合は上書きし直す
            update_user_meta($user_id, 'employment_status', $new);
        }
        return $action;
    }

    /**
     * $target_id を退職にしてはいけない理由（A8）。退職にしてよければ null。
     * 判定は RetirementGuard。ここでは本人か・管理者か・ほかの在籍中の管理者の人数を集める。
     */
    public static function retirement_block_reason(int $target_id, int $operator_id): ?string
    {
        $target_is_admin = \IMS\Support\UserRepository::is_system_admin($target_id);
        return RetirementGuard::block_reason(
            $target_id === $operator_id,
            $target_is_admin,
            $target_is_admin ? self::count_other_active_admins($target_id) : 0
        );
    }

    /**
     * $exclude_id を除いた、在籍中（退職以外）のシステム管理者の人数。
     * UserRepository::is_system_admin と同じく、administrator ロールか ims_manage_system 権限で数える。
     */
    private static function count_other_active_admins(int $exclude_id): int
    {
        $ids = array_merge(
            get_users(['role' => 'administrator', 'fields' => 'ID']),
            get_users(['capability' => 'ims_manage_system', 'fields' => 'ID'])
        );
        $count = 0;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id !== $exclude_id && !self::is_retired($id)) {
                $count++;
            }
        }
        return $count;
    }

    // ── 承認者候補 ─────────────────────────────────────────

    /**
     * 確認者（第1承認者）候補：approver 以上（approver / hr_admin / administrator）。
     * @return array<int, \WP_User>
     */
    public static function first_approver_candidates(): array
    {
        return get_users([
            'role__in' => ['approver', 'hr_admin', 'administrator'],
            'orderby'  => 'display_name',
        ]) ?: [];
    }

    /**
     * 最終承認者（第2承認者）候補：hr_admin 以上（hr_admin / administrator）。
     * @return array<int, \WP_User>
     */
    public static function final_approver_candidates(): array
    {
        return get_users(['role__in' => ['hr_admin', 'administrator'], 'orderby' => 'display_name']) ?: [];
    }

    // ── 属性の保存（検証つき） ───────────────────────────────

    /**
     * 基本情報・所属情報を保存する。
     * @return true|\WP_Error
     */
    public static function save_basic_and_org(int $user_id, array $input)
    {
        // 社員番号（一意）
        $employee_code = trim((string) ($input['employee_code'] ?? ''));
        if ($employee_code !== '' && self::employee_code_exists($employee_code, $user_id)) {
            return new \WP_Error('validation', 'その社員番号は既に使用されています。');
        }
        update_user_meta($user_id, 'employee_code', $employee_code);

        // 認証方式
        $auth_type = ($input['auth_type'] ?? 'password') === 'google_sso' ? 'google_sso' : 'password';
        update_user_meta($user_id, 'auth_type', $auth_type);

        // 所属系ID
        foreach (self::ORG_KEYS as $key) {
            $val = (int) ($input[$key] ?? 0);
            update_user_meta($user_id, $key, $val > 0 ? $val : '');
        }

        // 在籍状況
        $status = (string) ($input['employment_status'] ?? '在籍');
        if (!in_array($status, self::EMPLOYMENT_STATUSES, true)) {
            $status = '在籍';
        }
        update_user_meta($user_id, 'employment_status', $status);

        // 所定労働時間
        $hours = (float) ($input['scheduled_work_hours'] ?? 8.0);
        update_user_meta($user_id, 'scheduled_work_hours', number_format($hours, 2, '.', ''));

        return true;
    }

    /**
     * 入社日・退職日・週の所定労働日数・年間の所定労働日数を保存する（09 §3.2）。
     * 値は EmploymentTermsRule::validate() で確かめたもの。
     *
     * @param array<string, string> $values       項目キー => 値（'' は空欄）
     * @param bool                  $blank_clears true：空欄は未登録にする（社員編集画面）／false：空欄は変えない（社員CSV）
     */
    public static function save_employment_terms(int $user_id, array $values, bool $blank_clears): void
    {
        foreach (array_keys(EmploymentTermsRule::LABELS) as $key) {
            $value = (string) ($values[$key] ?? '');
            if ($value !== '') {
                update_user_meta($user_id, $key, $value);
            } elseif ($blank_clears) {
                delete_user_meta($user_id, $key);
            }
        }
    }

    /**
     * 今の入社日などの値（項目キー => 値。未登録は ''）。
     *
     * @return array<string, string>
     */
    public static function employment_terms(int $user_id): array
    {
        $values = [];
        foreach (array_keys(EmploymentTermsRule::LABELS) as $key) {
            $values[$key] = (string) get_user_meta($user_id, $key, true);
        }
        return $values;
    }

    /**
     * 承認者設定を保存する。自己承認禁止・権限レベル検証つき。
     * @return true|\WP_Error
     */
    public static function save_approvers(int $user_id, array $input)
    {
        $first = (int) ($input['first_approver_id'] ?? 0);
        $final = (int) ($input['final_approver_id'] ?? 0);

        // 自己承認の禁止
        if ($first === $user_id && $first !== 0) {
            return new \WP_Error('validation', '確認者に本人を設定することはできません。');
        }
        if ($final === $user_id && $final !== 0) {
            return new \WP_Error('validation', '最終承認者に本人を設定することはできません。');
        }

        // 権限レベルの検証
        if ($first > 0) {
            $u = get_userdata($first);
            if (!$u || !$u->has_cap('ims_approve')) {
                return new \WP_Error('validation', '確認者は承認者（上長）以上の権限を持つ社員を指定してください。');
            }
        }
        if ($final > 0) {
            $u = get_userdata($final);
            if (!$u || !$u->has_cap('ims_manage_users')) {
                return new \WP_Error('validation', '最終承認者は人事管理担当者以上の権限を持つ社員を指定してください。');
            }
        }

        update_user_meta($user_id, 'first_approver_id', $first > 0 ? $first : '');
        update_user_meta($user_id, 'final_approver_id', $final > 0 ? $final : '');
        return true;
    }

    /**
     * 給与・手当（センシティブ）を保存する。呼び出し側で ims_view_salary を必ず確認すること。
     *
     * 基本給・手当は「新しい金額」と「適用開始日」の両方が入っているものだけを履歴に追記する（5v-2）。
     * 入力の確かめは CompensationHistoryCalculator::validate_change()。正しくない入力は保存しない
     * （エラーの表示は AdminUserFields::validate が同じ判定で行う）。日付が空のときに今日の日付を
     * 黙って使うことはしない。同じ金額でも追記できる（取り消した行の日付を直すため）。
     *
     * @return true|\WP_Error
     */
    public static function save_sensitive(int $user_id, array $input, int $operator_id)
    {
        // 交通費単価・通勤片道距離（使い始める日つきで履歴に残し、04 が明細を計算し直す。A12）
        TravelConditionRepository::save(
            $user_id,
            (float) ($input['travel_unit_price'] ?? 0),
            (float) ($input['commute_one_way_km'] ?? 0),
            (string) ($input['travel_condition_from'] ?? ''),
            $operator_id
        );

        // 基本給
        $salary = CompensationHistoryCalculator::validate_change(
            (string) ($input['base_salary'] ?? ''),
            (string) ($input['base_salary_effective_date'] ?? ''),
            '基本給'
        );
        if ($salary['change'] !== null) {
            self::append_salary_history(
                $user_id,
                $salary['change']['amount'],
                $salary['change']['effective_date'],
                (string) ($input['base_salary_note'] ?? ''),
                $operator_id
            );
        }

        // 手当：allowance_amount[master_id] = 新しい金額 / allowance_date[master_id] = 適用開始日
        $amounts = (array) ($input['allowance_amount'] ?? []);
        $dates   = (array) ($input['allowance_date'] ?? []);
        foreach ($amounts as $master_id => $amount_raw) {
            $master_id = (int) $master_id;
            if ($master_id <= 0) {
                continue;
            }
            $check = CompensationHistoryCalculator::validate_change(
                is_scalar($amount_raw) ? (string) $amount_raw : '',
                is_scalar($dates[$master_id] ?? null) ? (string) $dates[$master_id] : '',
                '手当'
            );
            if ($check['change'] !== null) {
                self::append_allowance($user_id, $master_id, $check['change']['amount'], $check['change']['effective_date'], $operator_id);
            }
        }

        return true;
    }

    // ── 給与・手当の読取／追記／取り消し ───────────────────────────────

    /**
     * 今日時点で有効な基本給（取り消していない履歴のうち、適用開始日が今日以前の最新）。
     * 履歴が1件も無い社員（履歴を持つ前のデータ）は usermeta の base_salary を返す。
     */
    public static function current_base_salary(int $user_id): int
    {
        $rows = self::salary_rows($user_id);
        if ($rows === []) {
            return (int) get_user_meta($user_id, 'base_salary', true);
        }
        $current = CompensationHistoryCalculator::current($rows, current_time('Y-m-d'));
        return $current === null ? 0 : (int) $current['amount'];
    }

    public static function append_salary_history(int $user_id, int $amount, string $effective_date, string $note, int $operator_id): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'salary_history', [
            'user_id'        => $user_id,
            'base_salary'    => $amount,
            'effective_date' => $effective_date,
            'note'           => $note !== '' ? $note : null,
            'created_by'     => $operator_id,
            'created_at'     => current_time('mysql'), // 取り消し日時と同じくサイトの時刻（A41）
        ]);
        self::sync_base_salary_meta($user_id);
    }

    /**
     * 基本給の履歴（取り消した行も含む。画面の履歴表示・判定用）。
     * 行は CompensationHistoryCalculator の形（amount = base_salary）に読み替えて返す。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function salary_rows(int $user_id): array
    {
        global $wpdb;
        $t = $wpdb->prefix . 'salary_history';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, base_salary AS amount, effective_date, note, created_by, created_at, voided_at, voided_by
             FROM {$t} WHERE user_id = %d ORDER BY effective_date DESC, id DESC",
            $user_id
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /** 今日時点で有効な手当の金額（取り消していない行のみ）。設定が無ければ null。 */
    public static function current_allowance_amount(int $user_id, int $master_id): ?int
    {
        $current = CompensationHistoryCalculator::current(self::allowance_rows($user_id, $master_id), current_time('Y-m-d'));
        return $current === null ? null : (int) $current['amount'];
    }

    /**
     * 手当の履歴（取り消した行も含む）。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allowance_rows(int $user_id, int $master_id): array
    {
        global $wpdb;
        $t = $wpdb->prefix . 'user_allowances';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, amount, effective_date, created_by, created_at, voided_at, voided_by
             FROM {$t} WHERE user_id = %d AND allowance_master_id = %d ORDER BY effective_date DESC, id DESC",
            $user_id,
            $master_id
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    public static function append_allowance(int $user_id, int $master_id, int $amount, string $effective_date, int $operator_id): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'user_allowances', [
            'user_id'             => $user_id,
            'allowance_master_id' => $master_id,
            'amount'              => $amount,
            'effective_date'      => $effective_date,
            'created_by'          => $operator_id,
            'created_at'          => current_time('mysql'),
        ]);
    }

    /**
     * 間違えて登録した基本給の履歴を取り消す（5v-1。給与の監査データのため行は消さず、取り消しの印を付ける）。
     * 取り消した行は、今の金額・月次の給与スナップショットに使われなくなる。
     */
    public static function void_salary_history(int $user_id, int $id, int $operator_id): bool
    {
        global $wpdb;
        $ok = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}salary_history SET voided_at = %s, voided_by = %d
             WHERE id = %d AND user_id = %d AND voided_at IS NULL",
            current_time('mysql'),
            $operator_id,
            $id,
            $user_id
        ));
        if (!$ok) {
            return false;
        }
        self::sync_base_salary_meta($user_id);
        return true;
    }

    /** 間違えて登録した手当の履歴を取り消す（5v-1。行は消さない）。 */
    public static function void_allowance(int $user_id, int $id, int $operator_id): bool
    {
        global $wpdb;
        return (bool) $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}user_allowances SET voided_at = %s, voided_by = %d
             WHERE id = %d AND user_id = %d AND voided_at IS NULL",
            current_time('mysql'),
            $operator_id,
            $id,
            $user_id
        ));
    }

    /**
     * usermeta の base_salary を、履歴から求めた今日時点の基本給にそろえる（01 §3.4「現在の有効値」）。
     * 履歴が1件も無い社員は触らない。
     */
    private static function sync_base_salary_meta(int $user_id): void
    {
        if (self::salary_rows($user_id) === []) {
            return;
        }
        update_user_meta($user_id, 'base_salary', self::current_base_salary($user_id));
    }

    // ── ヘルパー ───────────────────────────────────────────

    public static function employee_code_exists(string $code, int $exclude_user_id = 0): bool
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'employee_code' AND meta_value = %s",
            $code
        ));
        foreach ($ids as $id) {
            if ((int) $id !== $exclude_user_id) {
                return true;
            }
        }
        return false;
    }

    /**
     * 社員番号から user_id を引く。未登録は null。CSV 突合キー解決に使う。
     */
    public static function user_id_by_employee_code(string $code): ?int
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'employee_code' AND meta_value = %s LIMIT 1",
            $code
        ));
        return $id ? (int) $id : null;
    }

    /** 所属・部署名の解決（一覧表示用） */
    public static function org_label(int $user_id): string
    {
        $aff_id  = (int) get_user_meta($user_id, 'affiliation_id', true);
        $dept_id = (int) get_user_meta($user_id, 'department_id', true);
        $parts = [];
        if ($aff_id > 0) {
            $row = MasterRepository::find('affiliation', $aff_id);
            if ($row) {
                $parts[] = $row['name'];
            }
        }
        if ($dept_id > 0) {
            $row = MasterRepository::find('department', $dept_id);
            if ($row) {
                $parts[] = $row['name'];
            }
        }
        return $parts ? implode(' / ', $parts) : '—';
    }
}
