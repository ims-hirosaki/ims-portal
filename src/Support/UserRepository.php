<?php

declare(strict_types=1);

namespace IMS\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 01_user_management.md §3.3 で定義された usermeta 属性への薄いアクセサ。
 * 各モジュールはこのクラス経由で属性を読み書きし、生の get_user_meta 呼び出しを
 * あちこちに散らさない（キー名の変更・型の変換をここに閉じ込める）。
 *
 * Phase 0 時点では基本情報の読み取りのみ。01モジュール実装時に、書き込み・
 * バリデーション（自己承認禁止・権限チェック等）をここに追加していく。
 */
final class UserRepository
{
    public static function get_employee_code(int $user_id): string
    {
        return (string) get_user_meta($user_id, 'employee_code', true);
    }

    public static function get_auth_type(int $user_id): string
    {
        $value = get_user_meta($user_id, 'auth_type', true);
        return $value === 'google_sso' ? 'google_sso' : 'password';
    }

    public static function get_employment_status(int $user_id): string
    {
        $value = get_user_meta($user_id, 'employment_status', true);
        return $value !== '' ? (string) $value : '在籍';
    }

    public static function is_retired(int $user_id): bool
    {
        return self::get_employment_status($user_id) === '退職';
    }

    /**
     * システム管理者（WordPress の administrator）のアカウントか（修正管理表 A1）。
     * ロールと、administrator だけが持つ ims_manage_system の両方で見る
     * （権限の付け直し漏れがあっても管理者を管理者として扱うため）。
     */
    public static function is_system_admin(int $user_id): bool
    {
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        if (!$user) {
            return false;
        }
        return in_array('administrator', (array) $user->roles, true) || $user->has_cap('ims_manage_system');
    }

    public static function get_first_approver_id(int $user_id): ?int
    {
        $value = get_user_meta($user_id, 'first_approver_id', true);
        return $value !== '' ? (int) $value : null;
    }

    public static function get_final_approver_id(int $user_id): ?int
    {
        $value = get_user_meta($user_id, 'final_approver_id', true);
        return $value !== '' ? (int) $value : null;
    }

    /**
     * 確認者・最終承認者が実際に承認できない理由の文（5x）。承認できるなら null。
     * $kind は ApproverRoleCheck::FIRST / FINAL。$short なら一覧用の短い印。判定は ApproverRoleCheck。
     */
    public static function approver_problem(int $approver_id, string $kind, bool $short = false): ?string
    {
        $user = $approver_id > 0 ? get_userdata($approver_id) : false;
        $info = $user ? [
            'name'    => (string) $user->display_name,
            'has_cap' => $user->has_cap(ApproverRoleCheck::required_cap($kind)),
            'retired' => self::is_retired($approver_id),
        ] : null;
        return $short ? ApproverRoleCheck::short_problem($kind, $info) : ApproverRoleCheck::problem($kind, $info);
    }

    public static function get_scheduled_work_hours(int $user_id): float
    {
        $value = get_user_meta($user_id, 'scheduled_work_hours', true);
        return $value !== '' ? (float) $value : 8.0;
    }

    /**
     * 通常勤務日のデフォルト事業（01 §3.3① default_business_id。03 §3.3 の自動割り当てに使う）。未設定は null。
     */
    public static function get_default_business_id(int $user_id): ?int
    {
        $value = (int) get_user_meta($user_id, 'default_business_id', true);
        return $value > 0 ? $value : null;
    }

    public static function get_affiliation_id(int $user_id): ?int
    {
        $value = get_user_meta($user_id, 'affiliation_id', true);
        return $value !== '' ? (int) $value : null;
    }

    public static function get_department_id(int $user_id): ?int
    {
        $value = get_user_meta($user_id, 'department_id', true);
        return $value !== '' ? (int) $value : null;
    }

    /** 交通費単価（円/km）→ 04_交通費モジュールが参照 */
    public static function get_travel_unit_price(int $user_id): float
    {
        $value = get_user_meta($user_id, 'travel_unit_price', true);
        return $value !== '' ? (float) $value : 0.0;
    }

    /** 通勤片道距離（km）→ 04_交通費モジュールが参照 */
    public static function get_commute_one_way_km(int $user_id): float
    {
        $value = get_user_meta($user_id, 'commute_one_way_km', true);
        return $value !== '' ? (float) $value : 0.0;
    }

    /**
     * 給与・手当等の機微情報は、呼び出し側で必ず ims_view_salary 権限を確認してから使うこと。
     * このメソッド自体は権限チェックを行わない（責務を呼び出し側に残すことで、
     * 「読めたが表示しなかった」漏洩パターンを防ぐ）。
     */
    public static function get_base_salary(int $user_id): int
    {
        $value = get_user_meta($user_id, 'base_salary', true);
        return $value !== '' ? (int) $value : 0;
    }
}
