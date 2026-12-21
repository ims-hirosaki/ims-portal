<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 付与の確認（09 §5.3。Phase 5z-7）：付与日が来た（または近く来る）法定の付与と、付与する・しないの入力ルール。純粋関数。
 *
 * ・付与日の並びは GrantScheduleCalculator、日数は GrantDaysCalculator。
 * ・管理を始めた日より前の付与日は出さない（その分は移行時の残日数として取り込んである）。
 * ・同じ付与日に、取り消していない法定の付与（付与しなかった記録＝0日も含む）か移行時の残日数があれば、済んだものとする。
 *   取り消すと、また出てくる（入れ直せる）。
 * ・退職日より後の付与日は出さない。
 */
final class DueGrantCalculator
{
    /** 付与日の何日前から一覧に出すか */
    public const LOOKAHEAD_DAYS = 30;
    public const MAX_DAYS       = 40;
    public const MAX_TEXT       = 100;

    /**
     * まだ済んでいない法定の付与。
     *
     * @param array{hire_date:string, weekly_work_days:string, annual_work_days:string, end_date:string} $terms 社員情報
     * @param float                            $daily_hours 1日の所定労働時間（時間）
     * @param array<string, mixed>             $settings    PaidLeaveSettings::get()
     * @param array<int, array<string, mixed>> $grants      その社員の付与の記録（取り消したものも含めてよい）
     * @return array<int, array<string, mixed>> 付与日の古い順。
     *   date・stage・service_months・expires_on・calculated_days（決められなければ null）・proportional・weekly_days_row・
     *   weekly_work_days・annual_work_days・weekly_hours・check_from〜check_to（出勤率を確かめる期間）・ready（付与日が来た）・overdue_days（付与日を過ぎた日数）・problem（付与できない理由。無ければ null）
     */
    public static function due(array $terms, float $daily_hours, array $settings, array $grants, string $today): array
    {
        $hire  = (string) ($terms['hire_date'] ?? '');
        $start = (string) ($settings['start_date'] ?? '');
        if ($hire === '' || $start === '') {
            return [];
        }
        $end    = (string) ($terms['end_date'] ?? '');
        $weekly = ($terms['weekly_work_days'] ?? '') === '' ? null : (int) $terms['weekly_work_days'];
        $annual = ($terms['annual_work_days'] ?? '') === '' ? null : (int) $terms['annual_work_days'];

        $done = [];
        foreach ($grants as $g) {
            if (empty($g['voided_at']) && in_array($g['grant_type'] ?? '', [GrantRepository::TYPE_STATUTORY, GrantRepository::TYPE_OPENING], true)) {
                $done[(string) $g['grant_date']] = true;
            }
        }

        $out  = [];
        $prev = $hire; // 出勤率を確かめる期間の初め（初回は入社日、以後は前回の付与日）
        foreach (GrantScheduleCalculator::schedule($hire, $settings, DateMath::add_days($today, self::LOOKAHEAD_DAYS)) as $s) {
            $date = $s['date'];
            $from = $prev;
            $prev = $date;
            if ($date < $start || isset($done[$date]) || ($end !== '' && $date > $end)) {
                continue;
            }
            $calc    = GrantDaysCalculator::days((int) $s['stage'], $weekly, $annual, $daily_hours);
            $problem = null;
            if ($calc === null) {
                $problem = '週の所定労働日数（または年間の所定労働日数）が未登録のため、日数を出せません。社員情報に入れてください。';
            } elseif ($calc['days'] === 0) {
                $problem = '年間の所定労働日数が48日未満のため、法律上の付与はありません。［今回は付与しない］で記録してください。';
            }
            $out[] = [
                'date'             => $date,
                'stage'            => (int) $s['stage'],
                'service_months'   => self::service_months($hire, $date),
                'expires_on'       => GrantEditRule::default_expiry($date),
                'calculated_days'  => $calc === null ? null : (int) $calc['days'],
                'proportional'     => $calc !== null && $calc['proportional'],
                'weekly_days_row'  => $calc['weekly_days_row'] ?? null,
                'weekly_work_days' => $weekly,
                'annual_work_days' => $annual,
                'weekly_hours'     => $calc['weekly_hours'] ?? null,
                'check_from'       => $from,
                'check_to'         => DateMath::add_days($date, -1),
                'ready'            => $date <= $today,
                'overdue_days'     => $date < $today ? self::days_between($date, $today) : 0,
                'problem'          => $problem,
            ];
        }
        return $out;
    }

    /**
     * ［付与する］の入力。日数を計算から変えたときは理由が要る。
     *
     * @param array<string, mixed> $entry due() の1件
     * @return array{days: ?float, errors: array<int, string>}
     */
    public static function check_grant(array $entry, string $days_raw, string $reason): array
    {
        if (!$entry['ready']) {
            return ['days' => null, 'errors' => ['付与日がまだ来ていません。付与日より前には付与できません。']];
        }
        if ($entry['problem'] !== null) {
            return ['days' => null, 'errors' => [(string) $entry['problem']]];
        }
        $days_raw = trim($days_raw);
        $days     = self::parse_days($days_raw);
        if ($days === null) {
            return ['days' => null, 'errors' => [sprintf('付与する日数は 0.5〜%d の 0.5 刻みで入れてください（「%s」）。付与しないときは［今回は付与しない］を押してください。', self::MAX_DAYS, $days_raw)]];
        }
        $reason = trim($reason);
        if ($days !== (float) $entry['calculated_days'] && $reason === '') {
            return ['days' => null, 'errors' => [sprintf('日数を計算（%d日）から変えたときは、理由を入れてください。', (int) $entry['calculated_days'])]];
        }
        if (mb_strlen($reason) > self::MAX_TEXT) {
            return ['days' => null, 'errors' => [sprintf('理由は %d 文字までにしてください。', self::MAX_TEXT)]];
        }
        return ['days' => $days, 'errors' => []];
    }

    /**
     * ［今回は付与しない］の入力。
     *
     * @param array<string, mixed> $entry due() の1件
     * @return array<int, string>
     */
    public static function check_skip(array $entry, string $reason): array
    {
        if (!$entry['ready']) {
            return ['付与日がまだ来ていません。'];
        }
        $reason = trim($reason);
        if ($reason === '') {
            return ['付与しない理由を入れてください（例：出勤率が8割に届かなかった）。'];
        }
        if (mb_strlen($reason) > self::MAX_TEXT) {
            return [sprintf('理由は %d 文字までにしてください。', self::MAX_TEXT)];
        }
        return [];
    }

    /**
     * 保存する行（付与する・しないの共通。しないときは $days = 0）。
     *
     * @param array<string, mixed> $entry due() の1件
     * @return array<string, mixed> GrantRepository::insert_statutory に渡す行
     */
    public static function record(int $user_id, array $entry, float $days, string $reason): array
    {
        $reason = trim($reason);
        if ($days <= 0) {
            $note = '付与なし：' . $reason;
        } elseif ($entry['calculated_days'] !== null && $days !== (float) $entry['calculated_days']) {
            $note = sprintf('計算は%d日。', (int) $entry['calculated_days']) . $reason;
        } else {
            $note = $reason;
        }
        return [
            'user_id'           => $user_id,
            'grant_date'        => (string) $entry['date'],
            'expires_on'        => (string) $entry['expires_on'],
            'granted_days'      => $days,
            'calculated_days'   => $entry['calculated_days'],
            'service_months'    => (int) $entry['service_months'],
            'weekly_work_days'  => $entry['weekly_work_days'],
            'annual_work_days'  => $entry['annual_work_days'],
            'weekly_work_hours' => $entry['weekly_hours'],
            'is_proportional'   => $entry['proportional'] ? 1 : 0,
            'note'              => $note === '' ? null : $note,
        ];
    }

    /** 勤続の月数（入社日から付与日まで。満の月数）。 */
    public static function service_months(string $hire, string $date): int
    {
        [$y1, $m1, $d1] = array_map('intval', explode('-', $hire));
        [$y2, $m2, $d2] = array_map('intval', explode('-', $date));
        $months = ($y2 - $y1) * 12 + ($m2 - $m1);
        // 月末で同じ日が無いとき（8月31日入社 → 2月28日）は、その月を満たしたとみなす
        if ($d2 < $d1 && $d2 !== (int) date('t', (int) strtotime($date))) {
            $months--;
        }
        return max(0, $months);
    }

    /** 「6年6か月」の形。 */
    public static function service_label(int $months): string
    {
        $y = intdiv($months, 12);
        $m = $months % 12;
        return ($y > 0 ? $y . '年' : '') . ($m > 0 || $y === 0 ? $m . 'か月' : '');
    }

    private static function days_between(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / 86400);
    }

    private static function parse_days(string $input): ?float
    {
        if (!preg_match('/\A\d{1,2}(\.\d)?\z/', $input)) {
            return null;
        }
        $v = (float) $input;
        if ($v <= 0 || $v > self::MAX_DAYS || fmod($v * 2, 1.0) !== 0.0) {
            return null;
        }
        return $v;
    }
}
