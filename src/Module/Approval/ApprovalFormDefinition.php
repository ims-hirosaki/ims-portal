<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\HourlyLeaveRule;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請種別ごとの入力項目と入力チェック（05 §2.1・§5.1.1・§6.4）。純粋関数（DB/WPに触れない）。
 *
 * 入力項目は wp_approval_meta の meta_key（§6.4）に合わせる。画面のフォーム・下書き保存・提出（5f-2）の
 * すべてがこのクラスを使い、判定を二重に書かない。
 *
 * ・$strict = false（下書き保存）：入力された項目の形式だけを見る（未入力は通す）。
 * ・$strict = true （提出）　　　：必須項目と、項目どうしの関係（終了日 ≥ 開始日 など）も見る。
 *
 * 決めごと（2026-12-17 ユーザー確認済み）：
 * ・対象日は今日の前後1年以内（事後申請を認める。年の入力ミスを防ぐための上限）。
 * ・有給の半日（AM/PM）・時間休は1日だけ（開始日 = 終了日）。
 * ・残業は日をまたいでよい（終了時刻が開始時刻より前なら翌日とみなす）。
 * ・人事が追加した種別は共通フォーム（対象日・金額・内容）。
 *
 * 要件定義書から補ったこと：
 * ・有給の時間休は取得時間帯（§5.1.1）を leave_time_start / leave_time_end に保存し、leave_hours（§6.4）はそこから計算する。
 * ・有給の取得理由は任意（年次有給休暇は理由を求められないため）。他の種別の理由・目的・内容は必須。
 * ・経費精算（expense。5m-1）：領収書は1ファイル・必須（2026-12-17 ユーザー確認済み）。金額は1円以上。
 *   領収書は先にアップロードしておき（ReceiptStore）、ここでは token（receipt_file）を受け取る。
 *   本人が使える token かは ctx['receipts'] で見て、元のファイル名・保存先・形式を申請に入れる。
 */
final class ApprovalFormDefinition
{
    public const CUSTOM = 'custom';

    private const TEXT_MAX   = 2000;
    private const SHORT_MAX  = 200;
    private const AMOUNT_MAX = 10000000;

    public const LEAVE_TYPES = [
        'full'    => '全日',
        'half_am' => '半日AM',
        'half_pm' => '半日PM',
        'hourly'  => '時間休',
    ];

    public const LATE_EARLY_TYPES = [
        'late'  => '遅刻',
        'early' => '早退',
    ];

    /**
     * 種別ごとの項目。type: date / time / text（1行）/ textarea / amount（円・整数）/ choice / business / trip（紐付け出張申請）
     *                   / receipt（領収書。5m-1）
     *
     * @return array<string, array<string, array{label:string, type:string, required:bool, choices?:array<string,string>}>>
     */
    public static function definitions(): array
    {
        return [
            ApprovalTypeCatalog::PAID_LEAVE => [
                'leave_type'       => ['label' => '区分', 'type' => 'choice', 'required' => true, 'choices' => self::LEAVE_TYPES],
                'leave_start_date' => ['label' => '開始日', 'type' => 'date', 'required' => true],
                'leave_end_date'   => ['label' => '終了日', 'type' => 'date', 'required' => true],
                'leave_time_start' => ['label' => '取得時間帯（開始）', 'type' => 'time', 'required' => false],
                'leave_time_end'   => ['label' => '取得時間帯（終了）', 'type' => 'time', 'required' => false],
                'reason'           => ['label' => '取得理由（任意）', 'type' => 'textarea', 'required' => false],
            ],
            ApprovalTypeCatalog::LATE_EARLY => [
                'target_date'     => ['label' => '対象日', 'type' => 'date', 'required' => true],
                'late_early_type' => ['label' => '種別', 'type' => 'choice', 'required' => true, 'choices' => self::LATE_EARLY_TYPES],
                'expected_time'   => ['label' => '予定時刻', 'type' => 'time', 'required' => true],
                'reason'          => ['label' => '理由', 'type' => 'textarea', 'required' => true],
            ],
            ApprovalTypeCatalog::EXPENSE => [
                'expense_date' => ['label' => '発生日', 'type' => 'date', 'required' => true],
                'payee'        => ['label' => '支払先', 'type' => 'text', 'required' => true],
                'amount'       => ['label' => '金額（円）', 'type' => 'amount', 'required' => true],
                'receipt_file' => ['label' => '領収書', 'type' => 'receipt', 'required' => true],
                'business_id'  => ['label' => '紐付け事業', 'type' => 'business', 'required' => true],
                'purpose'      => ['label' => '目的', 'type' => 'textarea', 'required' => true],
            ],
            ApprovalTypeCatalog::OVERTIME => [
                'target_date'         => ['label' => '対象日', 'type' => 'date', 'required' => true],
                'overtime_start_time' => ['label' => '予定開始時刻', 'type' => 'time', 'required' => true],
                'overtime_end_time'   => ['label' => '予定終了時刻', 'type' => 'time', 'required' => true],
                'reason'              => ['label' => '申請理由', 'type' => 'textarea', 'required' => true],
            ],
            ApprovalTypeCatalog::BUSINESS_TRIP => [
                'trip_start_date' => ['label' => '開始日', 'type' => 'date', 'required' => true],
                'trip_end_date'   => ['label' => '終了日', 'type' => 'date', 'required' => true],
                'destination'     => ['label' => '目的地', 'type' => 'text', 'required' => true],
                'purpose'         => ['label' => '出張目的', 'type' => 'textarea', 'required' => true],
                'estimated_cost'  => ['label' => '概算費用（円・任意）', 'type' => 'amount', 'required' => false],
            ],
            ApprovalTypeCatalog::TRIP_ALLOWANCE => [
                'period_start'              => ['label' => '対象期間（開始）', 'type' => 'date', 'required' => true],
                'period_end'                => ['label' => '対象期間（終了）', 'type' => 'date', 'required' => true],
                'business_trip_approval_id' => ['label' => '紐付ける出張申請（任意）', 'type' => 'trip', 'required' => false],
                'allowance_amount'          => ['label' => '手当金額（円）', 'type' => 'amount', 'required' => true],
                'business_id'               => ['label' => '紐付け事業', 'type' => 'business', 'required' => true],
                'description'               => ['label' => '内容', 'type' => 'textarea', 'required' => true],
            ],
            self::CUSTOM => [
                'target_date' => ['label' => '対象日（任意）', 'type' => 'date', 'required' => false],
                'amount'      => ['label' => '金額（円・任意）', 'type' => 'amount', 'required' => false],
                'content'     => ['label' => '内容', 'type' => 'textarea', 'required' => true],
            ],
        ];
    }

    /**
     * 申請画面で使うフォームのキー。初期の種別は type_code、追加した種別は CUSTOM。
     */
    public static function form_key(string $type_code): ?string
    {
        if (!ApprovalTypeCatalog::is_builtin($type_code)) {
            return self::CUSTOM;
        }
        return isset(self::definitions()[$type_code]) ? $type_code : null;
    }

    /**
     * 入力チェックと整形。
     *
     * @param array<string, mixed> $input 画面から送られた値（項目名 => 値）
     * @param array{today:string, business_ids:int[], trip_ids:int[], receipts?:array<string, array{path:string, name:string, mime:string}>, scheduled_minutes?:int} $ctx
     *        today：今日（Y-m-d）。business_ids：選べる事業。trip_ids：紐付けられる本人の出張申請。
     *        receipts：付けられる領収書（token => 保存先・元のファイル名・形式。ReceiptStore::available）。
     * @return array{ok:true, meta:array<string, string>}|array{ok:false, errors:array<string, string>}
     */
    public static function validate(string $form_key, array $input, bool $strict, array $ctx): array
    {
        $defs = self::definitions()[$form_key] ?? null;
        if ($defs === null) {
            return ['ok' => false, 'errors' => ['_form' => 'この申請の種類は、申請画面から申請できません。']];
        }

        $meta = [];
        $errors = [];
        foreach ($defs as $key => $def) {
            $raw = $input[$key] ?? '';
            $value = is_scalar($raw) ? self::clean((string) $raw, $def['type'] === 'textarea') : null;
            if ($value === null) {
                $errors[$key] = "{$def['label']}の形式が正しくありません。";
                continue;
            }
            if ($value === '') {
                if ($strict && $def['required']) {
                    $errors[$key] = self::required_message($def);
                }
                continue;
            }
            $error = self::check_value($def, $value, $ctx);
            if ($error !== null) {
                $errors[$key] = $error;
                continue;
            }
            $meta[$key] = self::normalize_value($def['type'], $value);
        }

        if ($errors === []) {
            $errors = self::check_relations($form_key, $meta, $strict, $ctx);
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        // 有給の時間休：時間帯から時間数（leave_hours。§6.4）を求める。時間休以外では時間帯を保存しない。
        if ($form_key === ApprovalTypeCatalog::PAID_LEAVE) {
            if (($meta['leave_type'] ?? '') === 'hourly' && isset($meta['leave_time_start'], $meta['leave_time_end'])) {
                $minutes = self::minutes($meta['leave_time_end']) - self::minutes($meta['leave_time_start']);
                $meta['leave_hours'] = rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.');
            } elseif (($meta['leave_type'] ?? '') !== 'hourly') {
                unset($meta['leave_time_start'], $meta['leave_time_end']);
            }
        }

        // 経費精算の領収書：元のファイル名・保存先・形式も申請に入れる（画面の表示とファイルを渡すときに使う）。
        if (isset($meta['receipt_file'])) {
            $r = $ctx['receipts'][$meta['receipt_file']];
            $meta['receipt_name'] = (string) $r['name'];
            $meta['receipt_path'] = (string) $r['path'];
            $meta['receipt_mime'] = (string) $r['mime'];
        }

        return ['ok' => true, 'meta' => $meta];
    }

    /** 残業が日をまたぐか（終了時刻が開始時刻より前）。画面の「翌」表示にも使う。 */
    public static function is_overnight(string $start, string $end): bool
    {
        return self::minutes($end) < self::minutes($start);
    }

    /**
     * @param array{label:string, type:string, choices?:array<string,string>} $def
     * @param array{today:string, business_ids:int[], trip_ids:int[]} $ctx
     */
    private static function check_value(array $def, string $value, array $ctx): ?string
    {
        $label = $def['label'];
        switch ($def['type']) {
            case 'date':
                if (!self::is_date($value)) {
                    return "{$label}を正しい日付で入力してください。";
                }
                $today = new \DateTimeImmutable($ctx['today']);
                if ($value < $today->modify('-1 year')->format('Y-m-d') || $value > $today->modify('+1 year')->format('Y-m-d')) {
                    return "{$label}は、今日の前後1年以内の日付にしてください。";
                }
                return null;
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? null : "{$label}を「09:00」の形で入力してください。";
            case 'text':
                return mb_strlen($value) > self::SHORT_MAX ? "{$label}は " . self::SHORT_MAX . ' 文字までです。' : null;
            case 'textarea':
                return mb_strlen($value) > self::TEXT_MAX ? "{$label}は " . self::TEXT_MAX . ' 文字までです。' : null;
            case 'amount':
                $digits = str_replace(',', '', $value);
                if (!ctype_digit($digits)) {
                    return "{$label}は半角数字（円）で入力してください。";
                }
                if ((int) $digits > self::AMOUNT_MAX) {
                    return "{$label}が大きすぎます。";
                }
                return null;
            case 'choice':
                return isset($def['choices'][$value]) ? null : "{$label}を選んでください。";
            case 'business':
                return ctype_digit($value) && in_array((int) $value, $ctx['business_ids'], true) ? null : "{$label}を選んでください。";
            case 'trip':
                return ctype_digit($value) && in_array((int) $value, $ctx['trip_ids'], true) ? null : "{$label}は、ご自身の出張申請から選んでください。";
            case 'receipt':
                return ReceiptRules::is_token($value) && isset($ctx['receipts'][$value]) && ReceiptRules::is_path((string) $ctx['receipts'][$value]['path'])
                    ? null : "{$label}のファイルが見つかりません。もう一度添付してください。";
        }
        return null;
    }

    /**
     * @param array<string, string> $m
     * @return array<string, string>
     */
    private static function check_relations(string $form_key, array $m, bool $strict, array $ctx = []): array
    {
        $e = [];
        $range = [
            ApprovalTypeCatalog::PAID_LEAVE     => ['leave_start_date', 'leave_end_date'],
            ApprovalTypeCatalog::BUSINESS_TRIP  => ['trip_start_date', 'trip_end_date'],
            ApprovalTypeCatalog::TRIP_ALLOWANCE => ['period_start', 'period_end'],
        ][$form_key] ?? null;
        if ($range !== null && isset($m[$range[0]], $m[$range[1]]) && $m[$range[1]] < $m[$range[0]]) {
            $e[$range[1]] = '終了日は開始日と同じか、それより後にしてください。';
        }

        if ($form_key === ApprovalTypeCatalog::PAID_LEAVE) {
            $type = $m['leave_type'] ?? '';
            if (in_array($type, ['half_am', 'half_pm', 'hourly'], true) && isset($m['leave_start_date'], $m['leave_end_date']) && $m['leave_start_date'] !== $m['leave_end_date']) {
                $e['leave_end_date'] = '半日・時間休は1日だけです。開始日と終了日を同じ日にしてください（何日も取るときは1日ずつ申請してください）。';
            }
            if ($type === 'hourly') {
                if ($strict && !isset($m['leave_time_start'])) {
                    $e['leave_time_start'] = '時間休の取得時間帯（開始）を入力してください。';
                }
                if ($strict && !isset($m['leave_time_end'])) {
                    $e['leave_time_end'] = '時間休の取得時間帯（終了）を入力してください。';
                }
                if (isset($m['leave_time_start'], $m['leave_time_end']) && self::minutes($m['leave_time_end']) <= self::minutes($m['leave_time_start'])) {
                    $e['leave_time_end'] = '取得時間帯の終了は、開始より後の時刻にしてください。';
                } elseif (isset($m['leave_time_start'], $m['leave_time_end'])) {
                    // A22：1時間単位・所定労働時間より短く（勤怠への書き込みと同じルール）。
                    $rule_error = HourlyLeaveRule::error(
                        self::minutes($m['leave_time_end']) - self::minutes($m['leave_time_start']),
                        isset($ctx['scheduled_minutes']) ? (int) $ctx['scheduled_minutes'] : null
                    );
                    if ($rule_error !== null) {
                        $e['leave_time_end'] = $rule_error;
                    }
                }
            }
        }

        if ($form_key === ApprovalTypeCatalog::EXPENSE && isset($m['amount']) && (int) $m['amount'] < 1) {
            $e['amount'] = '金額は1円以上で入力してください。';
        }

        if ($form_key === ApprovalTypeCatalog::OVERTIME && isset($m['overtime_start_time'], $m['overtime_end_time']) && $m['overtime_start_time'] === $m['overtime_end_time']) {
            $e['overtime_end_time'] = '予定終了時刻は、予定開始時刻と違う時刻にしてください（日をまたぐときは翌日の時刻を入力します）。';
        }
        return $e;
    }

    private static function normalize_value(string $type, string $value): string
    {
        if ($type === 'amount') {
            return (string) (int) str_replace(',', '', $value);
        }
        if ($type === 'business' || $type === 'trip') {
            return (string) (int) $value;
        }
        return $value;
    }

    /** 前後の空白（全角を含む）を除き、制御文字を取り除く（複数行の項目は改行を残す）。null は形式不正。 */
    private static function clean(string $value, bool $multiline): ?string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $value) ?? '';
        return preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $value) ?? '';
    }

    private static function is_date(string $v): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $i] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $i;
    }

    /** @param array{label:string, type:string} $def */
    private static function required_message(array $def): string
    {
        $label = $def['label'];
        if ($def['type'] === 'receipt') {
            return "{$label}のファイルを添付してください。";
        }
        return in_array($def['type'], ['choice', 'business', 'trip'], true) ? "{$label}を選んでください。" : "{$label}を入力してください。";
    }
}
