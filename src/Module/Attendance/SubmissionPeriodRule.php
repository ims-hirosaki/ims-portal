<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次勤務表を提出してよい時期かの判定（03 §3.4。修正管理表 A53）。純粋関数。
 *
 * 出勤・退勤の打刻は提出後の月にも入る（止めると実際の勤務が記録できない）。そのため、
 * 打刻がもう入らない状態になるまで提出を受け付けない。
 * ・対象期間の最終日より前 … 提出できない
 * ・最終日の当日           … その日の退勤が済んでいれば提出できる（締め日が最終日の設定で、当日中に出せるように）
 * ・最終日より後           … 提出できる。ただし、最終日からの勤務（夜勤）がまだ続いていれば、退勤するまで提出できない
 */
final class SubmissionPeriodRule
{
    /**
     * @param string $today             今日（'Y-m-d'）
     * @param string $period_end        対象期間の最終日（'Y-m-d'）
     * @param bool   $last_day_finished 最終日の退勤が済んでいるか
     * @param bool   $working           対象期間の勤務がまだ続いているか（出勤して退勤していない）
     * @return string|null 提出できない理由。提出できるなら null
     */
    public static function error(string $today, string $period_end, bool $last_day_finished, bool $working): ?string
    {
        if ($today < $period_end || ($today === $period_end && !$last_day_finished)) {
            $end = self::label($period_end);
            return "対象期間（{$end}まで）が終わっていないため、まだ提出できません。{$end}の退勤のあとから提出できます（{$end}がお休みの方は、翌日から提出できます）。";
        }
        if ($working) {
            return 'まだ退勤していない勤務があるため、提出できません。退勤のあとに提出してください。';
        }
        return null;
    }

    private static function label(string $date): string
    {
        [, $month, $day] = array_map('intval', explode('-', $date));
        return "{$month}月{$day}日";
    }
}
