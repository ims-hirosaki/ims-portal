<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 時間休の1日分の時間数と、1年に取れる時間休（5日分）の残り（労働基準法 第39条第4項。09 §2.4・§4.5）。純粋関数。
 *
 * ・1日分の時間数 ＝ 1日の所定労働時間の1時間未満を切り上げた時間数（7時間30分 → 8時間）。
 * ・1年の区切りは、対象の日の時点でいちばん新しい法定の付与日から1年。法定の付与がまだ無ければ、いちばん新しい付与（移行時の残日数など）から1年。
 * ・上限を超える申請は受け付けない（残日数不足の「注意だけ」とは扱いが違う。§6）。
 */
final class HourlyAllowanceCalculator
{
    public const MAX_DAYS = 5;

    /** 1日分の時間数（所定労働時間の分 → 時間。1時間未満は切り上げ。0以下なら 0）。 */
    public static function day_hours(int $scheduled_minutes): int
    {
        return $scheduled_minutes > 0 ? (int) ceil($scheduled_minutes / 60) : 0;
    }

    /**
     * $date を含む1年の、時間休の上限・使った時間・残り。
     *
     * @param array<int, array<string, mixed>> $grants 付与（grant_type・grant_date・voided_at）
     * @param array<int, array<string, mixed>> $usages 取得（LeaveUsage の形。先の日付の決裁済みも含めて渡す）
     * @return array{window_start:string|null, window_end:string|null, limit_hours:int, used_hours:int, remaining_hours:int}
     */
    public static function evaluate(array $grants, array $usages, string $date, int $day_hours): array
    {
        $limit = self::MAX_DAYS * max(0, $day_hours);
        $start = self::window_start($grants, $date);
        if ($start === null) {
            return ['window_start' => null, 'window_end' => null, 'limit_hours' => $limit, 'used_hours' => 0, 'remaining_hours' => $limit];
        }
        $end  = DateMath::year_end($start);
        $used = 0;
        foreach ($usages as $u) {
            $d = (string) ($u['date'] ?? '');
            if (($u['kind'] ?? '') === LeaveUsage::HOURLY && $d >= $start && $d <= $end) {
                $used += (int) ($u['hours'] ?? 0);
            }
        }
        return ['window_start' => $start, 'window_end' => $end, 'limit_hours' => $limit, 'used_hours' => $used, 'remaining_hours' => max(0, $limit - $used)];
    }

    /**
     * 時間休の申請が上限を超えないか。超えるならスタッフ向けの文、超えなければ null。
     *
     * @param array<int, array<string, mixed>> $grants
     * @param array<int, array<string, mixed>> $usages この申請を含めない取得
     */
    public static function error(array $grants, array $usages, string $date, int $hours, int $day_hours): ?string
    {
        $e = self::evaluate($grants, $usages, $date, $day_hours);
        if ($hours <= $e['remaining_hours']) {
            return null;
        }
        return sprintf(
            '時間休は1年で %d時間（5日分）までです。あと %d時間 取れます。',
            $e['limit_hours'],
            $e['remaining_hours']
        );
    }

    /** $date 時点でいちばん新しい法定の付与日（無ければ、いちばん新しい付与日）。どちらも無ければ null。 */
    private static function window_start(array $grants, string $date): ?string
    {
        $statutory = null;
        $any       = null;
        foreach ($grants as $g) {
            $gd = (string) ($g['grant_date'] ?? '');
            if (!empty($g['voided_at']) || $gd === '' || $gd > $date) {
                continue;
            }
            if ($any === null || $gd > $any) {
                $any = $gd;
            }
            if (($g['grant_type'] ?? '') === 'statutory' && ($statutory === null || $gd > $statutory)) {
                $statutory = $gd;
            }
        }
        return $statutory ?? $any;
    }
}
