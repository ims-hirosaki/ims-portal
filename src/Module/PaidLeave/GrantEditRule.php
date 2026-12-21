<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 付与の取消・会社独自の追加付与・管理を始めた日の変更の入力ルール（09 §5.5・§3.1。Phase 5z-6）。純粋関数。
 */
final class GrantEditRule
{
    public const MAX_DAYS        = 40;
    public const MAX_TEXT        = 100;
    /** 追加付与の付与日は、今日から1年先まで（打ち間違いを防ぐ） */
    public const MAX_AHEAD_YEARS = 1;

    /**
     * 会社独自の追加付与。
     *
     * @param array<string, mixed> $input grant_date・granted_days・expires_on（空なら付与日から2年）・note（名目。必須）
     * @return array{values: ?array{grant_date:string, expires_on:string, granted_days:float, note:string}, errors: array<int, string>}
     */
    public static function validate_extra(array $input, string $start_date, string $today): array
    {
        $errors = [];
        if ($start_date === '') {
            return ['values' => null, 'errors' => ['先に「設定」で管理を始めた日を入れてください。']];
        }

        $grant_raw = trim((string) ($input['grant_date'] ?? ''));
        $grant     = OpeningImportCalculator::parse_date($grant_raw);
        if ($grant === null) {
            $errors[] = $grant_raw === '' ? '付与日を入れてください。' : sprintf('付与日は「2027-04-01」の形で入れてください（「%s」）。', $grant_raw);
        } elseif ($grant < $start_date) {
            $errors[] = sprintf('付与日は、管理を始めた日（%s）以降にしてください。それより前の分は「残日数の取り込み」で入れます。', $start_date);
        } elseif ($grant > DateMath::add_years($today, self::MAX_AHEAD_YEARS)) {
            $errors[] = '付与日は、今日から1年先までにしてください。';
        }

        $days_raw = trim((string) ($input['granted_days'] ?? ''));
        $days     = self::parse_days($days_raw);
        if ($days === null) {
            $errors[] = sprintf('日数は 0.5〜%d の 0.5 刻みで入れてください（「%s」）。', self::MAX_DAYS, $days_raw);
        }

        $exp_raw = trim((string) ($input['expires_on'] ?? ''));
        $expires = null;
        if ($grant !== null) {
            $max = self::default_expiry($grant);
            if ($exp_raw === '') {
                $expires = $max;
            } else {
                $expires = OpeningImportCalculator::parse_date($exp_raw);
                if ($expires === null) {
                    $errors[] = sprintf('有効期限は「2029-03-31」の形で入れてください（「%s」）。', $exp_raw);
                } elseif ($expires < $grant || $expires > $max) {
                    $errors[] = sprintf('有効期限は、付与日から2年以内（%s まで）にしてください。', $max);
                    $expires  = null;
                }
            }
        }

        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '') {
            $errors[] = '名目（例：創立記念の特別付与）を入れてください。';
        } elseif (mb_strlen($note) > self::MAX_TEXT) {
            $errors[] = sprintf('名目は %d 文字までにしてください。', self::MAX_TEXT);
        }

        if ($errors !== []) {
            return ['values' => null, 'errors' => $errors];
        }
        return ['values' => ['grant_date' => (string) $grant, 'expires_on' => (string) $expires, 'granted_days' => (float) $days, 'note' => $note], 'errors' => []];
    }

    /**
     * 付与の取消。
     *
     * @param array<string, mixed>|null $grant 取り消す付与（見つからなければ null）
     * @return array<int, string>
     */
    public static function validate_void(?array $grant, string $reason): array
    {
        if ($grant === null) {
            return ['取り消す付与が見つかりません。'];
        }
        if (!empty($grant['voided_at'])) {
            return ['この付与は、すでに取り消してあります。'];
        }
        $reason = trim($reason);
        if ($reason === '') {
            return ['取り消す理由を入れてください。'];
        }
        if (mb_strlen($reason) > self::MAX_TEXT) {
            return [sprintf('理由は %d 文字までにしてください。', self::MAX_TEXT)];
        }
        return [];
    }

    /**
     * 管理を始めた日を変えてよいか。付与の記録（取り消していないもの）が1件でもあれば変えられない。
     *
     * 移行時の残日数は「管理を始めた日の時点の残り」として取り込んでいるため、日を動かすと取得を二重に引いたり、
     * 引き漏らしたりする。変えるときは付与をすべて取り消してから（取り込み直す）。
     */
    public static function start_date_change_error(string $current, string $new, int $active_grants): ?string
    {
        if ($current === $new || $active_grants <= 0) {
            return null;
        }
        return sprintf(
            '付与の記録（取り込んだ残日数など）が %d 件あるため、管理を始めた日は変えられません。'
            . '変えるときは、有給の一覧の社員ごとの詳細から付与をすべて取り消し、新しい日で取り込み直してください。',
            $active_grants
        );
    }

    /** 付与日から2年の前日。 */
    public static function default_expiry(string $grant_date): string
    {
        return DateMath::add_days(DateMath::add_years($grant_date, 2), -1);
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
