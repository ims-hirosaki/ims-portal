<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

/**
 * 在宅勤務の区分（完全在宅／半日在宅）の判定（03 §3.6）。DB/WPに触れない純粋関数。
 *
 * 保存されている区分（wp_daily_attendance.remote_work）は本人が選んだ値のまま残し、勤怠フラグと合わせた
 * 「実際に効く区分」は effective() で求める（あとから有給になった日・有給が取り消された日も、選び直さずに正しく扱うため）。
 * ・有給・振替休の日 … 在宅の対象外
 * ・半日休の日       … 残りの半日を自宅で働いた日。どちらを選んでいても半日在宅として扱い、出社は無い
 * ・それ以外の日     … 選んだ区分のまま
 */
final class RemoteWorkCalculator
{
    public const NONE = 'none';
    public const FULL = 'full';
    public const HALF = 'half';

    /** wp_daily_attendance.remote_work が取り得る値（DDLのENUMと一致させる）。 */
    public const VALUES = [self::NONE, self::FULL, self::HALF];

    /** 働かない日のフラグ（在宅を選べない）。 */
    private const NO_WORK_FLAGS = [
        AttendanceFlagCalculator::PAID_LEAVE,
        AttendanceFlagCalculator::LEGAL_SUBSTITUTE,
        AttendanceFlagCalculator::SCHEDULED_SUBSTITUTE,
    ];

    private const HALF_LEAVE_FLAGS = [AttendanceFlagCalculator::HALF_DAY_AM, AttendanceFlagCalculator::HALF_DAY_PM];

    /** その日に選べる区分。選べない日（有給・振替休）は空。 @return string[] */
    public static function options(string $flag): array
    {
        if (in_array($flag, self::NO_WORK_FLAGS, true)) {
            return [];
        }
        return in_array($flag, self::HALF_LEAVE_FLAGS, true) ? [self::NONE, self::HALF] : self::VALUES;
    }

    /** 勤怠フラグと合わせて、実際に効く区分。 */
    public static function effective(string $flag, string $stored): string
    {
        $options = self::options($flag);
        if ($options === [] || !in_array($stored, [self::FULL, self::HALF], true)) {
            return self::NONE;
        }
        return in_array($stored, $options, true) ? $stored : self::HALF;
    }

    /** 出社していない日か（通勤交通費が0円になる日。04 §3.1）。 */
    public static function is_without_office(string $flag, string $stored): bool
    {
        $effective = self::effective($flag, $stored);
        return $effective === self::FULL
            || ($effective === self::HALF && in_array($flag, self::HALF_LEAVE_FLAGS, true));
    }

    /** 選んだ区分を保存してよいか。よければ null、だめなら理由。 */
    public static function change_error(string $flag, string $value): ?string
    {
        if (!in_array($value, self::VALUES, true)) {
            return '在宅の区分が正しくありません。';
        }
        if ($value === self::NONE || in_array($value, self::options($flag), true)) {
            return null;
        }
        return self::options($flag) === []
            ? '有給・振替休の日は、在宅を選べません。'
            : '半日休の日は「' . self::label(self::HALF, $flag) . '」を選んでください。';
    }

    /**
     * 期間内の在宅の日数。出勤・退勤の打刻がそろい、実際に働いた日だけを数える（予定を先に選んだ日・休んだ日は数えない）。
     *
     * @param array<string, array<string, mixed>> $days AttendanceGridService::month_data()['days']
     * @return array{full:int, half:int}
     */
    public static function counts(array $days): array
    {
        $counts = ['full' => 0, 'half' => 0];
        foreach ($days as $day) {
            if ((int) ($day['rounded_actual_minutes'] ?? 0) <= 0) {
                continue;
            }
            $kind = self::effective((string) ($day['attendance_flag'] ?? AttendanceFlagCalculator::NONE), (string) ($day['remote_work'] ?? self::NONE));
            if ($kind !== self::NONE) {
                $counts[$kind]++;
            }
        }
        return $counts;
    }

    /** 画面の表示名。半日休の日の半日在宅は、出社が無いことが分かる名前にする。 */
    public static function label(string $value, string $flag = AttendanceFlagCalculator::NONE): string
    {
        return match ($value) {
            self::FULL => '完全在宅',
            self::HALF => in_array($flag, self::HALF_LEAVE_FLAGS, true) ? '在宅（出社なし）' : '半日在宅',
            default    => 'なし',
        };
    }

    /** 日数の表示名（「完全在宅 3日／半日在宅 1日」。どちらも無ければ「0日」）。 @param array{full:int, half:int} $counts */
    public static function counts_label(array $counts): string
    {
        $parts = [];
        if ($counts['full'] > 0) {
            $parts[] = '完全在宅 ' . $counts['full'] . '日';
        }
        if ($counts['half'] > 0) {
            $parts[] = '半日在宅 ' . $counts['half'] . '日';
        }
        return $parts === [] ? '0日' : implode('／', $parts);
    }
}
