<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 休日の設定（法定休日・所定休日）の読み書き（03 §2.4。Phase 5j-1。ユーザー確認済み）。
 *
 * ・会社全体：wp_options の ims_holiday_settings = ['legal_weekday' => int|null, 'scheduled_weekdays' => int[]]
 * ・社員ごとの所定休日：usermeta ims_scheduled_holiday_weekdays = ['weekdays' => int[]]
 *   （meta が無い＝会社の標準どおり。空配列＝その社員は所定休日なし）
 * 読むときも HolidayCalendar で正規化し、法定休日の曜日は所定休日から必ず除く。
 */
final class HolidaySettings
{
    public const OPTION    = 'ims_holiday_settings';
    public const USER_META = 'ims_scheduled_holiday_weekdays';

    public static function legal_weekday(): ?int
    {
        $saved = get_option(self::OPTION, []);
        return is_array($saved) ? HolidayCalendar::normalize_weekday($saved['legal_weekday'] ?? null) : null;
    }

    /** @return array<int, int> 会社の標準の所定休日の曜日 */
    public static function company_scheduled_weekdays(): array
    {
        $saved = get_option(self::OPTION, []);
        if (!is_array($saved)) {
            return [];
        }
        return HolidayCalendar::normalize_weekdays($saved['scheduled_weekdays'] ?? [], self::legal_weekday());
    }

    public static function save_company(?int $legal_weekday, array $scheduled_weekdays): void
    {
        $legal = HolidayCalendar::normalize_weekday($legal_weekday);
        update_option(self::OPTION, [
            'legal_weekday'      => $legal,
            'scheduled_weekdays' => HolidayCalendar::normalize_weekdays($scheduled_weekdays, $legal),
        ], false);
    }

    /** @return array<int, int>|null 社員ごとの所定休日の曜日。null＝会社の標準どおり */
    public static function user_override(int $user_id): ?array
    {
        $saved = get_user_meta($user_id, self::USER_META, true);
        if (!is_array($saved) || !array_key_exists('weekdays', $saved)) {
            return null;
        }
        return HolidayCalendar::normalize_weekdays($saved['weekdays'], self::legal_weekday());
    }

    /** @param array<int, int>|null $weekdays null なら社員ごとの設定を消して会社の標準に戻す */
    public static function save_user(int $user_id, ?array $weekdays): void
    {
        if ($weekdays === null) {
            delete_user_meta($user_id, self::USER_META);
            return;
        }
        update_user_meta($user_id, self::USER_META, [
            'weekdays' => HolidayCalendar::normalize_weekdays($weekdays, self::legal_weekday()),
        ]);
    }

    /** @return array<int, int> その社員に実際に使う所定休日の曜日 */
    public static function scheduled_weekdays_for(int $user_id): array
    {
        return self::user_override($user_id) ?? self::company_scheduled_weekdays();
    }

    /** その社員にとって、その日が出勤日／所定休日／法定休日のどれか。 */
    public static function kind_for(int $user_id, string $date): string
    {
        return HolidayCalendar::kind($date, self::legal_weekday(), self::scheduled_weekdays_for($user_id));
    }
}
