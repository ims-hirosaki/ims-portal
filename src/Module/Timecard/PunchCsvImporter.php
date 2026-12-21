<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

use IMS\Module\Attendance\AutoAllocationService;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Module\User\Csv\CsvImporter;
use IMS\Module\User\EmployeeRepository;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * テスト期間中の臨時機能「勤怠の CSV 取り込み」の保存（02 §4.3 の実装メモ）。
 *
 * 判定は PunchCsvCalculator（純粋関数）。ここは DB が要る確認（社員・退職・締め・提出・既存の打刻）と保存だけを行う。
 * 既存の打刻には一切触れない（その日に打刻が1件でもあれば、その行は飛ばす）。
 */
final class PunchCsvImporter
{
    /**
     * @return array{
     *   total:int, imported:int,
     *   errors:array<int, array{line:int, code:string, messages:array<int,string>}>,
     *   fatal:?string
     * }
     */
    public static function import(string $file_path): array
    {
        $result = ['total' => 0, 'imported' => 0, 'errors' => [], 'fatal' => null];

        $raw = @file_get_contents($file_path);
        if ($raw === false || $raw === '') {
            $result['fatal'] = 'ファイルを読み込めませんでした。';
            return $result;
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $result['fatal'] = '文字コードが UTF-8 ではありません。Excel では「CSV UTF-8（コンマ区切り）」で保存してください。';
            return $result;
        }

        $eval = PunchCsvCalculator::evaluate(CsvImporter::parse_csv($raw), current_time('Y-m-d'), current_time('mysql'));
        if ($eval['fatal'] !== null) {
            $result['fatal'] = $eval['fatal'];
            return $result;
        }
        $result['total']  = count($eval['valid']) + count($eval['errors']);
        $result['errors'] = $eval['errors'];

        $uid_cache = [];
        foreach ($eval['valid'] as $row) {
            $error = self::import_row($row, $uid_cache);
            if ($error !== null) {
                $result['errors'][] = ['line' => $row['line'], 'code' => $row['code'], 'messages' => [$error]];
                continue;
            }
            $result['imported']++;
        }

        usort($result['errors'], static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
        return $result;
    }

    /**
     * 取り込み済みの日（目印 NOTE の付いた、取り消されていない打刻がある日）について、
     * 事業別時間の自動割り当てを判定し直す（03 §3.3。5t-1 より前に取り込んだ日の割り当て用）。
     * 判定と保存は AutoAllocationService::resync_day() に任せる（手入力の日・提出後の月などは触らない）。
     *
     * @return array{days:int, assigned:int, no_default_codes:array<int,string>}
     */
    public static function reallocate_imported_days(): array
    {
        global $wpdb;
        $table = Schema::logs_table();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DISTINCT user_id, work_date FROM {$table}
                 WHERE note = %s AND voided_at IS NULL
                 ORDER BY user_id ASC, work_date ASC",
                PunchCsvCalculator::NOTE
            ),
            ARRAY_A
        );

        $result = ['days' => 0, 'assigned' => 0, 'no_default_codes' => []];
        $checked_users = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $user_id = (int) $row['user_id'];
            $result['days']++;
            if (!isset($checked_users[$user_id])) {
                $checked_users[$user_id] = true;
                if (UserRepository::get_default_business_id($user_id) === null) {
                    $code = (string) get_user_meta($user_id, 'employee_code', true);
                    $result['no_default_codes'][] = $code !== '' ? $code : ('ID ' . $user_id);
                }
            }
            if (AutoAllocationService::resync_day($user_id, (string) $row['work_date']) !== null) {
                $result['assigned']++;
            }
        }
        return $result;
    }

    /**
     * 1行（1人の1日分）を保存する。
     *
     * @param array{line:int, code:string, work_date:string, punches:array<int, array{punch_type:string, punched_at:string}>} $row
     * @param array<string, ?int> $uid_cache
     * @return string|null エラーの文言。成功なら null
     */
    private static function import_row(array $row, array &$uid_cache): ?string
    {
        $code = $row['code'];
        if (!array_key_exists($code, $uid_cache)) {
            $uid_cache[$code] = EmployeeRepository::user_id_by_employee_code($code);
        }
        $user_id = $uid_cache[$code];
        if ($user_id === null) {
            return sprintf('社員番号「%s」の社員が見つかりません。', $code);
        }
        if (UserRepository::is_retired($user_id)) {
            return '退職済みの社員です。';
        }

        $work_date = $row['work_date'];
        if (MonthlyClosing::is_locked($user_id, $work_date)) {
            return 'この月度は締め済みです。';
        }
        if (!MonthlySummaryService::is_editable($user_id, SalaryCycleSettings::year_month_for_date($work_date))) {
            return 'この月度の勤怠は提出済みです。';
        }

        if (!Repository::lock_user_punches($user_id, 3)) {
            return 'この社員の打刻を処理中でした。もう一度取り込んでください。';
        }
        try {
            if (Repository::logs_for_date($user_id, $work_date) !== []) {
                return 'この日はすでに打刻があるため、取り込みませんでした（上書きはしません）。';
            }

            $rows = [];
            foreach ($row['punches'] as $p) {
                $rows[] = [
                    'user_id'        => $user_id,
                    'work_date'      => $work_date,
                    'punch_type'     => $p['punch_type'],
                    'punched_at'     => $p['punched_at'],
                    'is_auto_filled' => 0,
                    'note'           => PunchCsvCalculator::NOTE,
                ];
            }
            $ids = Repository::insert_punches_atomic($rows);
            if ($ids === false) {
                return '保存に失敗しました。';
            }
        } finally {
            Repository::unlock_user_punches($user_id);
        }

        // 03 の日次勤怠・04 の通勤交通費を作り直す（打刻の追加と同じ受け口）。
        // 退勤打刻のフックは出さない（残業のずれの Chat を取り込みで飛ばさないため）。
        $last = $rows[count($rows) - 1];
        do_action('ims_timecard_punch_added', $user_id, $work_date, $last['punched_at'], (int) end($ids));

        return null;
    }
}
