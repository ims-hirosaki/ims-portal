<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 経費精算の領収書（05 §2.4・§8.3。Phase 5m-1）の判定。純粋関数（DB/WPに触れない）。
 *
 * 決めごと（2026-12-17 ユーザー確認済み）：1申請に1ファイル・必須。複数枚あるときは1つの PDF にまとめてもらう。
 * 形式は JPEG・PNG・PDF（拡張子ではなく中身で判定する）。1ファイルの上限は設定で変える（初期値 10MB）。
 *
 * 保存の流れ（ReceiptStore）：
 * ・選んだ時点でアップロードし、ランダムな32桁の英数字（token）を名前にして保存する。申請にはこの token を入れる。
 * ・アップロードしただけで申請に使われなかったファイルは、1日たったら消す（申請に付けたファイルは消さない）。
 * ・一度も提出していない下書きから外れたファイル（差し替え・下書きの削除）は、その場で消す（5ab-8）。提出したことのあるものは消さない。
 */
final class ReceiptRules
{
    /** 中身の形式 => 保存する拡張子 */
    public const TYPES = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];

    public const DEFAULT_MAX_MB = 10;
    public const MAX_MB_LIMIT   = 50;
    /** アップロードしただけのファイルを残しておく時間（秒） */
    public const UNUSED_TTL = 86400;
    /** 1人が「まだ提出していない領収書」（アップロードしただけ＋下書き）として持てる数（5ab-8） */
    public const MAX_UNSUBMITTED = 50;

    private const NAME_MAX = 100;

    public static function is_token(string $token): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/', $token);
    }

    /** 保存先（アップロード先の approvals/ からの位置）。'2026/12/<token>.pdf' の形だけを認める（../ などを通さない）。 */
    public static function is_path(string $path): bool
    {
        return (bool) preg_match('/^\d{4}\/\d{2}\/[a-f0-9]{32}\.(jpg|png|pdf)$/', $path);
    }

    public static function path_for(string $year_month_slash, string $token, string $mime): ?string
    {
        $ext = self::TYPES[$mime] ?? null;
        $path = $ext !== null ? "{$year_month_slash}/{$token}.{$ext}" : null;
        return $path !== null && self::is_path($path) ? $path : null;
    }

    /**
     * アップロードされたファイルを受け付けるか。受け付けなければ画面に出す文。
     *
     * @param int    $php_error     $_FILES[...]['error']（UPLOAD_ERR_*）
     * @param string $detected_mime 中身から判定した形式（finfo）
     */
    public static function upload_error(int $php_error, string $detected_mime, int $size, int $max_bytes): ?string
    {
        $limit = self::size_label($max_bytes);
        if ($php_error === 1 || $php_error === 2) { // UPLOAD_ERR_INI_SIZE / UPLOAD_ERR_FORM_SIZE
            return "ファイルが大きすぎます。{$limit}までのファイルにしてください。";
        }
        if ($php_error === 4) { // UPLOAD_ERR_NO_FILE
            return 'ファイルを選んでください。';
        }
        if ($php_error !== 0) {
            return 'ファイルを受け取れませんでした。もう一度お試しください。';
        }
        if ($size <= 0) {
            return 'ファイルが空です。別のファイルを選んでください。';
        }
        if ($size > $max_bytes) {
            return "ファイルが大きすぎます（" . self::size_label($size) . "）。{$limit}までのファイルにしてください。";
        }
        if (!isset(self::TYPES[$detected_mime])) {
            return '領収書は JPEG・PNG・PDF のファイルにしてください。';
        }
        return null;
    }

    /** 画面に出すファイル名。フォルダ名や制御文字を取り、長すぎれば切る。空なら「領収書.pdf」など。 */
    public static function clean_name(string $name, string $mime): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = trim($name);
        if (mb_strlen($name) > self::NAME_MAX) {
            $name = mb_substr($name, 0, self::NAME_MAX);
        }
        return $name !== '' ? $name : '領収書.' . (self::TYPES[$mime] ?? 'pdf');
    }

    /** 10485760 → '10MB'、1572864 → '1.5MB'、358400 → '350KB'。 */
    public static function size_label(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . 'MB';
        }
        return max(1, (int) ceil($bytes / 1024)) . 'KB';
    }

    /** 設定画面の上限（MB）。1〜50 の整数だけを認める。 */
    public static function normalize_max_mb($value): ?int
    {
        $value = is_string($value) ? trim($value) : $value;
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $mb = (int) $value;
            return $mb >= 1 && $mb <= self::MAX_MB_LIMIT ? $mb : null;
        }
        return null;
    }

    /** まだ提出していない領収書が多すぎるときに画面に出す文。受け付けてよければ null。 */
    public static function count_error(int $unsubmitted): ?string
    {
        return $unsubmitted >= self::MAX_UNSUBMITTED
            ? 'まだ提出していない領収書が' . self::MAX_UNSUBMITTED . '件あるため、これ以上アップロードできません。下書きの申請を提出するか、使わない下書きを削除してください（申請に付けなかったファイルは、1日ほどたつと自動で消えます）。'
            : null;
    }

    /**
     * アップロードしただけのファイルの一覧から、時間切れのものを分ける。
     *
     * @param array<string, array{at:int}> $uploads token => 情報
     * @return array{keep:array<string, array>, expired:array<string, array>}
     */
    public static function split_expired(array $uploads, int $now): array
    {
        $keep = [];
        $expired = [];
        foreach ($uploads as $token => $info) {
            if (!self::is_token((string) $token) || !is_array($info)) {
                continue;
            }
            if ($now - (int) ($info['at'] ?? 0) > self::UNUSED_TTL) {
                $expired[$token] = $info;
            } else {
                $keep[$token] = $info;
            }
        }
        return ['keep' => $keep, 'expired' => $expired];
    }

    /**
     * 領収書を開いてよいか（§8.3「申請の閲覧権限を持たないユーザーがファイルを直接取得できない」）。
     * 申請者本人／提出時点の承認ルートに入っている承認者／人事管理担当者以上。下書きは本人だけ。
     *
     * @param array<int, array{approver_id:int}>|null $steps 提出時点の承認ルート
     */
    public static function can_view(int $viewer_id, int $applicant_id, string $status, ?array $steps, bool $is_manager): bool
    {
        if ($viewer_id <= 0) {
            return false;
        }
        if ($viewer_id === $applicant_id) {
            return true;
        }
        if ($status === ApprovalStateMachine::DRAFT) {
            return false;
        }
        return $is_manager || ApprovalReviewCalculator::can_view($steps, $viewer_id);
    }

    /** ブラウザで開くときの Content-Disposition（日本語のファイル名にも対応）。 */
    public static function disposition(string $name, string $mime): string
    {
        $ascii = 'receipt.' . (self::TYPES[$mime] ?? 'pdf');
        return 'inline; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
