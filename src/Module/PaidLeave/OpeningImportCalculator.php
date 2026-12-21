<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 移行時の残日数の CSV を確かめる（09 §5.4）。純粋関数。
 *
 * 1行 ＝ 社員1人の1回分の付与：社員番号・付与日・残っている日数・端数の時間・有効期限（空なら付与日から2年）。
 * エラーの行だけ取り込まず、ほかの行は取り込める（社員CSVの取り込みと同じ考え方）。
 */
final class OpeningImportCalculator
{
    public const COLUMNS = ['社員番号', '付与日', '残っている日数', '端数の時間', '有効期限'];
    private const MAX_DAYS  = 40;  // 繰越分と合わせても 20日 + 20日
    private const MAX_HOURS = 23;

    /**
     * @param array<int, array<int, string>> $rows        CSV の行（CsvImporter::parse_csv の形。見出しの行があってもよい）
     * @param array<string, int>             $code_to_uid 社員番号 => 社員ID（見つかった社員だけ）
     * @param string                         $start_date  管理を始めた日（設定）
     * @param array<int, string>             $existing    すでに取り込んである「社員ID|付与日」
     * @return array{ok: array<int, array<string, mixed>>, errors: array<int, array{line:int, code:string, messages:array<int,string>}>}
     */
    public static function check(array $rows, array $code_to_uid, string $start_date, array $existing): array
    {
        $ok     = [];
        $errors = [];
        $seen   = array_fill_keys($existing, 'db');

        foreach ($rows as $i => $cells) {
            $line  = $i + 1;
            $cells = array_map(static fn($v): string => trim((string) $v), array_pad(array_slice($cells, 0, 5), 5, ''));
            [$code, $grant_raw, $days_raw, $hours_raw, $expires_raw] = $cells;
            if ($i === 0 && $code === self::COLUMNS[0]) {
                continue; // 見出しの行
            }

            $messages = [];
            $uid = null;
            if ($code === '') {
                $messages[] = '社員番号が空です。';
            } elseif (!isset($code_to_uid[$code])) {
                $messages[] = sprintf('社員番号「%s」の社員が見つかりません。', $code);
            } else {
                $uid = (int) $code_to_uid[$code];
            }

            $grant = self::parse_date($grant_raw);
            if ($grant === null) {
                $messages[] = sprintf('付与日は「2026-04-01」または「2026/4/1」の形で入力してください（「%s」）。', $grant_raw);
            } elseif ($grant > $start_date) {
                $messages[] = sprintf('付与日（%s）が管理を始めた日（%s）より後です。管理を始めた日の時点で残っている分だけを入れてください。', $grant, $start_date);
            }

            $days = self::parse_days($days_raw === '' ? '0' : $days_raw);
            if ($days === null) {
                $messages[] = sprintf('残っている日数は 0〜%d の、0.5 刻みの数で入力してください（「%s」）。', self::MAX_DAYS, $days_raw);
            }
            $hours = self::parse_hours($hours_raw === '' ? '0' : $hours_raw);
            if ($hours === null) {
                $messages[] = sprintf('端数の時間は 0〜%d の整数で入力してください（「%s」）。', self::MAX_HOURS, $hours_raw);
            }
            if ($days !== null && $hours !== null && $days <= 0 && $hours <= 0) {
                $messages[] = '残っている日数と時間がどちらも0です。残りが無い付与は入れなくてかまいません。';
            }

            $expires = null;
            if ($grant !== null) {
                $limit   = DateMath::add_days(DateMath::add_years($grant, 2), -1);
                $expires = $expires_raw === '' ? $limit : self::parse_date($expires_raw);
                if ($expires === null) {
                    $messages[] = sprintf('有効期限は「2026-04-01」または「2026/4/1」の形で入力してください（「%s」）。', $expires_raw);
                } elseif ($expires < $grant || $expires > $limit) {
                    $messages[] = sprintf('有効期限（%s）は、付与日から2年以内（%s〜%s）にしてください。', $expires, $grant, $limit);
                } elseif ($expires < $start_date) {
                    $messages[] = sprintf('有効期限（%s）が管理を始めた日（%s）より前のため、もう使えない有給です。入れなくてかまいません。', $expires, $start_date);
                }
            }

            if ($messages === [] && $uid !== null && $grant !== null) {
                $key = $uid . '|' . $grant;
                if (isset($seen[$key])) {
                    $messages[] = $seen[$key] === 'db'
                        ? sprintf('この社員の付与日 %s の残日数は、すでに取り込んであります。直すときは、社員ごとの詳細で取り消してから入れ直してください。', $grant)
                        : sprintf('同じ社員・同じ付与日（%s）の行が、ファイルの中に2つ以上あります。', $grant);
                }
                $seen[$key] = 'file';
            }

            if ($messages !== []) {
                $errors[] = ['line' => $line, 'code' => $code, 'messages' => $messages];
                continue;
            }
            $ok[] = [
                'line'          => $line,
                'code'          => $code,
                'user_id'       => (int) $uid,
                'grant_date'    => (string) $grant,
                'expires_on'    => (string) $expires,
                'granted_days'  => (float) $days,
                'granted_hours' => (int) $hours,
            ];
        }
        return ['ok' => $ok, 'errors' => $errors];
    }

    /** 「2026-04-01」「2026/4/1」を Y-m-d に。 */
    public static function parse_date(string $input): ?string
    {
        if (!preg_match('#\A(\d{4})[-/](\d{1,2})[-/](\d{1,2})\z#', trim($input), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
    }

    private static function parse_days(string $input): ?float
    {
        if (!preg_match('/\A\d{1,2}(\.\d)?\z/', $input)) {
            return null;
        }
        $v = (float) $input;
        if ($v < 0 || $v > self::MAX_DAYS || fmod($v * 2, 1.0) !== 0.0) {
            return null;
        }
        return $v;
    }

    private static function parse_hours(string $input): ?int
    {
        if (!preg_match('/\A\d{1,2}\z/', $input) || (int) $input > self::MAX_HOURS) {
            return null;
        }
        return (int) $input;
    }
}
