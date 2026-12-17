<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請種別の初期6種別（05_approval_workflow.md §2.1）と、初期登録で足りない分を求める判定（純粋関数。DB/WPに触れない）。
 *
 * 初期登録は「type_code がまだ無い種別だけ入れる」。そのため何度実行しても重複せず、
 * 人事が名前を変えたり無効にしたりした種別も上書きしない（§2.1「hr_admin / administrator が追加・無効化できる」）。
 *
 * 人事が追加した種別（5e）の type_code は CUSTOM_PREFIX + 連番（custom_1, custom_2 …）を自動で付ける。
 * 追加した種別は共通の簡単なフォーム（対象日・金額・内容）で申請し、他モジュールへの連動は無い（2026-12-17 ユーザー確認済み）。
 */
final class ApprovalTypeCatalog
{
    public const PAID_LEAVE     = 'paid_leave';
    public const LATE_EARLY     = 'late_early';
    public const EXPENSE        = 'expense';
    public const OVERTIME       = 'overtime';
    public const BUSINESS_TRIP  = 'business_trip';
    public const TRIP_ALLOWANCE = 'trip_allowance';

    /** 人事が追加した種別の type_code の頭 */
    public const CUSTOM_PREFIX = 'custom_';

    /**
     * 初期の6種別（§2.1 の表の順）。
     *
     * @return array<int, array{type_code:string, type_name:string, sort_order:int}>
     */
    public static function defaults(): array
    {
        $names = [
            self::PAID_LEAVE     => '有給休暇申請',
            self::LATE_EARLY     => '遅刻・早退申請',
            self::EXPENSE        => '経費精算申請',
            self::OVERTIME       => '残業申請',
            self::BUSINESS_TRIP  => '出張申請',
            self::TRIP_ALLOWANCE => '出張手当申請',
        ];
        $rows = [];
        $order = 1;
        foreach ($names as $code => $name) {
            $rows[] = ['type_code' => $code, 'type_name' => $name, 'sort_order' => $order++];
        }
        return $rows;
    }

    /**
     * 登録済みの type_code を受け取り、まだ無い初期種別の行を返す。
     *
     * @param string[] $existing_codes
     * @return array<int, array{type_code:string, type_name:string, sort_order:int}>
     */
    public static function missing(array $existing_codes): array
    {
        $existing = array_flip(array_map('strval', $existing_codes));
        return array_values(array_filter(
            self::defaults(),
            static fn(array $row): bool => !isset($existing[$row['type_code']])
        ));
    }

    /** 初期の6種別か（専用のフォーム・連動がある）。追加した種別は false。 */
    public static function is_builtin(string $type_code): bool
    {
        return in_array($type_code, array_column(self::defaults(), 'type_code'), true);
    }

    /**
     * 追加する種別に付ける type_code（使われていない最小の custom_N ではなく、今ある最大の N + 1。
     * 番号を使い回さないので、過去の申請の種別と取り違えない）。
     *
     * @param string[] $existing_codes
     */
    public static function next_custom_code(array $existing_codes): string
    {
        $max = 0;
        foreach ($existing_codes as $code) {
            if (preg_match('/^' . self::CUSTOM_PREFIX . '(\d+)$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        return self::CUSTOM_PREFIX . ($max + 1);
    }
}
