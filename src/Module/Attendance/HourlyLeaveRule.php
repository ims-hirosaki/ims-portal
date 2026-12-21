<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 時間休の時間数のルール（修正管理表 A22。2026-12-21 ユーザー確認済み）。純粋関数。
 *
 * ・1時間単位で取る（労働基準法の時間単位年休に合わせる。30分・1時間30分などは不可）。
 * ・1日の所定労働時間より短くする（8時間の人は最大7時間。所定と同じだけ休むときは「全日」で申請する）。
 *
 * 有給休暇申請の入力チェック（ApprovalFormDefinition）と、勤怠への書き込み（AttendanceFlagService）の
 * 両方からこれを呼ぶ（同じ判定を二重に書かない）。
 */
final class HourlyLeaveRule
{
    /** 取得の単位（分）。 */
    public const UNIT_MINUTES = 60;

    /**
     * 時間休の時間数がルールに合わなければ、その理由（スタッフ向けの文）。合っていれば null。
     *
     * @param int      $minutes           取る時間（分）
     * @param int|null $scheduled_minutes 1日の所定労働時間（分）。null なら上限は見ない（単位だけ確かめる）
     */
    public static function error(int $minutes, ?int $scheduled_minutes): ?string
    {
        if ($minutes <= 0) {
            return '時間休の時間を入力してください。';
        }
        if ($minutes % self::UNIT_MINUTES !== 0) {
            return '時間休は1時間単位で取ります。取得時間帯は「9:00〜11:00」のように、ちょうど1時間・2時間…になるようにしてください。';
        }
        if ($scheduled_minutes !== null && $scheduled_minutes > 0 && $minutes >= $scheduled_minutes) {
            $max = self::max_minutes($scheduled_minutes);
            if ($max === 0) {
                return '1日の所定労働時間（' . self::hours_label($scheduled_minutes) . '）が1時間以下のため、時間休は取れません。「全日」で申請してください。';
            }
            return '時間休は、1日の所定労働時間（' . self::hours_label($scheduled_minutes) . '）より短くしてください（最大 ' . intdiv($max, 60) . ' 時間まで）。'
                . '1日休むときは「全日」で申請してください。';
        }
        return null;
    }

    /** 所定労働時間（分）のときに取れる時間休の最大（分）。取れなければ 0。 */
    public static function max_minutes(int $scheduled_minutes): int
    {
        if ($scheduled_minutes <= self::UNIT_MINUTES) {
            return 0;
        }
        return intdiv($scheduled_minutes - 1, self::UNIT_MINUTES) * self::UNIT_MINUTES;
    }

    /** 480 → '8時間'、450 → '7時間30分'。 */
    private static function hours_label(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h . '時間' . ($m > 0 ? $m . '分' : '');
    }
}
