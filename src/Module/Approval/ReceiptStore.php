<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\Capabilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 経費精算の領収書の保存と表示（05 §2.4「local」・§8.3。Phase 5m-1）。判定は ReceiptRules。
 *
 * ・保存先：アップロード先フォルダの approvals/YYYY/MM/<token>.<拡張子>（YYYY/MM はアップロードした月）。
 *   approvals/ には PHP を動かさず外から読ませない .htaccess と空の index.php を置く。
 *   .htaccess が効かないサーバーでも、ファイル名は推測できない32桁の英数字なので一覧も取れない。
 * ・ファイルは必ず `/portal/approval/?receipt=<申請ID>` を通して渡す（ReceiptRules::can_view で確かめる）。
 * ・アップロードしただけのファイルは、本人のユーザー情報（_ims_receipt_uploads）に覚えておき、
 *   申請（下書き保存・提出）に付けた時点で一覧から外す（同じファイルを別の申請に使い回させない）。
 *   1日たっても付けなかったものは、次にアップロードしたときと1日1回の定期処理（ReceiptCleanup）で消す。
 * ・一度も提出していない下書きから外れたファイルは、その場で消す（discard。5ab-8）。提出したことのあるファイルは消さない。
 * ・申請に入れる値：receipt_file（token）・receipt_name（元のファイル名）・receipt_path・receipt_mime。
 *   §6.4 の receipt_url は Google ドライブに保存したとき（06）のリンク用に残しておく。
 * ・Google ドライブへの保存（§2.4 google_drive）は 06 で足す。
 */
final class ReceiptStore
{
    public const OPTION   = 'ims_approval_files';
    private const USER_META = '_ims_receipt_uploads';
    private const DIR       = 'approvals';

    public static function max_mb(): int
    {
        $opt = get_option(self::OPTION, []);
        return ReceiptRules::normalize_max_mb(is_array($opt) ? ($opt['max_mb'] ?? null) : null) ?? ReceiptRules::DEFAULT_MAX_MB;
    }

    /** 実際に受け付ける上限（設定値と、サーバーが受け取れる大きさの小さいほう）。 */
    public static function max_bytes(): int
    {
        $setting = self::max_mb() * 1048576;
        $server  = (int) wp_max_upload_size();
        return $server > 0 ? min($setting, $server) : $setting;
    }

    public static function save_max_mb(int $mb): void
    {
        update_option(self::OPTION, ['max_mb' => $mb], false);
    }

    /**
     * アップロードを受け付けて保存する。
     *
     * @param array<string, mixed> $file $_FILES の1件
     * @return array{token:string, name:string, size:int, size_label:string, mime:string}|\WP_Error
     */
    public static function upload(int $user_id, array $file)
    {
        $tmp   = (string) ($file['tmp_name'] ?? '');
        $error = (int) ($file['error'] ?? 4);
        $size  = (int) ($file['size'] ?? 0);
        $mime  = '';
        if ($error === 0) {
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                return new \WP_Error('validation', 'ファイルを受け取れませんでした。もう一度お試しください。');
            }
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = $finfo ? (string) finfo_file($finfo, $tmp) : '';
            if ($finfo) {
                finfo_close($finfo);
            }
        }
        $message = ReceiptRules::upload_error($error, $mime, $size, self::max_bytes());
        if ($message !== null) {
            return new \WP_Error('validation', $message, ['errors' => ['receipt_file' => $message]]);
        }

        self::purge_unused($user_id);
        $message = ReceiptRules::count_error(count(self::uploads($user_id)) + ApprovalRepository::count_draft_receipts($user_id));
        if ($message !== null) {
            return new \WP_Error('validation', $message, ['errors' => ['receipt_file' => $message]]);
        }

        $token = bin2hex(random_bytes(16));
        $path  = ReceiptRules::path_for(current_time('Y/m'), $token, $mime);
        $base  = self::base_dir();
        if ($path === null || $base === null || !wp_mkdir_p(dirname($base . '/' . $path))) {
            return new \WP_Error('db_error', 'ファイルを保存できませんでした。管理者に連絡してください。');
        }
        $dest = $base . '/' . $path;
        if (!move_uploaded_file($tmp, $dest)) {
            return new \WP_Error('db_error', 'ファイルを保存できませんでした。もう一度お試しください。');
        }
        @chmod($dest, 0640);

        $name = ReceiptRules::clean_name((string) ($file['name'] ?? ''), $mime);
        $list = self::uploads($user_id);
        $list[$token] = ['path' => $path, 'name' => $name, 'mime' => $mime, 'size' => $size, 'at' => time()];
        update_user_meta($user_id, self::USER_META, $list);

        return ['token' => $token, 'name' => $name, 'size' => $size, 'size_label' => ReceiptRules::size_label($size), 'mime' => $mime];
    }

    /**
     * 申請に付けられる領収書（入力チェック ApprovalFormDefinition::validate の ctx['receipts']）。
     * 本人がアップロードしたばかりのものと、その申請にすでに付いているもの。
     *
     * @return array<string, array{path:string, name:string, mime:string}>
     */
    public static function available(int $user_id, ?int $approval_id): array
    {
        $out = [];
        // 時間切れのものは、定期処理が消すところかもしれないので付けさせない
        foreach (ReceiptRules::split_expired(self::uploads($user_id), time())['keep'] as $token => $info) {
            $out[$token] = ['path' => (string) $info['path'], 'name' => (string) $info['name'], 'mime' => (string) $info['mime']];
        }
        if ($approval_id !== null) {
            $current = self::attached($approval_id);
            if ($current !== null) {
                $out[$current['token']] = ['path' => $current['path'], 'name' => $current['name'], 'mime' => $current['mime']];
            }
        }
        return $out;
    }

    /** 申請に付けたので、アップロードしただけの一覧から外す。 */
    public static function mark_attached(int $user_id, string $token): void
    {
        $list = self::uploads($user_id);
        if (isset($list[$token])) {
            unset($list[$token]);
            update_user_meta($user_id, self::USER_META, $list);
        }
    }

    /** @return array{token:string, path:string, name:string, mime:string}|null */
    public static function attached(int $approval_id): ?array
    {
        $in = ApprovalRepository::input_meta($approval_id);
        $token = (string) ($in['receipt_file'] ?? '');
        $path  = (string) ($in['receipt_path'] ?? '');
        if (!ReceiptRules::is_token($token) || !ReceiptRules::is_path($path)) {
            return null;
        }
        return ['token' => $token, 'path' => $path, 'name' => (string) ($in['receipt_name'] ?? ''), 'mime' => (string) ($in['receipt_mime'] ?? '')];
    }

    /** `/portal/approval/?receipt=<申請ID>`：権限を確かめてファイルを渡す。 */
    public static function serve(int $approval_id, int $viewer_id): void
    {
        $row  = ApprovalRepository::find($approval_id);
        $file = $row !== null ? self::attached($approval_id) : null;
        $ok   = $row !== null && ReceiptRules::can_view(
            $viewer_id,
            (int) $row['user_id'],
            (string) $row['status'],
            ApprovalRepository::route_snapshot($approval_id),
            Capabilities::can_manage_masters()
        );
        if (!$ok || $file === null) {
            wp_die(esc_html__('この領収書を開く権限がないか、領収書が見つかりません。', 'ims-portal'), '', ['response' => $ok ? 404 : 403]);
        }
        $base = self::base_dir();
        $full = $base !== null ? $base . '/' . $file['path'] : '';
        if ($full === '' || !is_file($full) || !is_readable($full)) {
            wp_die(esc_html__('領収書のファイルが見つかりません。管理者に連絡してください。', 'ims-portal'), '', ['response' => 404]);
        }
        $mime = isset(ReceiptRules::TYPES[$file['mime']]) ? $file['mime'] : 'application/octet-stream';

        nocache_headers();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string) filesize($full));
        header('Content-Disposition: ' . ReceiptRules::disposition($file['name'], $mime));
        header('X-Content-Type-Options: nosniff');
        readfile($full);
        exit;
    }

    /** @return array<string, array{path:string, name:string, mime:string, size:int, at:int}> */
    private static function uploads(int $user_id): array
    {
        $list = get_user_meta($user_id, self::USER_META, true);
        return is_array($list) ? $list : [];
    }

    /**
     * 一度も提出していない下書きから外れたファイルを消す（差し替え・下書きの削除。5ab-8）。申請の保存が終わってから呼ぶ。
     * 消せなかったときは「アップロードしただけ」の一覧に戻し、あとで定期処理が消す。
     *
     * @param array{token:string, path:string, name:string, mime:string} $file attached() の結果
     */
    public static function discard(int $user_id, array $file): void
    {
        if (!self::delete_file($file['token'], $file['path'])) {
            $list = self::uploads($user_id);
            $list[$file['token']] = ['path' => $file['path'], 'name' => $file['name'], 'mime' => $file['mime'], 'size' => 0, 'at' => time()];
            update_user_meta($user_id, self::USER_META, $list);
        }
    }

    /** 全員分の、1日たっても申請に付けなかったファイルを消す（1日1回。ReceiptCleanup）。 */
    public static function purge_all_unused(): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::USER_META));
        foreach ((array) $ids as $user_id) {
            // 申請の保存中に重ならないよう、付けられなくなって（available）から1時間おいて消す
            self::purge_unused((int) $user_id, HOUR_IN_SECONDS);
        }
    }

    /** ファイルを1つ消す。どこかの申請に付いていれば消さない。もう残す必要がなければ true。 */
    private static function delete_file(string $token, string $path): bool
    {
        if (!ReceiptRules::is_token($token) || !ReceiptRules::is_path($path) || ApprovalRepository::is_receipt_used($token)) {
            return true;
        }
        $base = self::base_dir();
        if ($base === null) {
            return false;
        }
        $full = $base . '/' . $path;
        if (is_file($full)) {
            wp_delete_file($full);
            clearstatcache(true, $full);
        }
        return !is_file($full);
    }

    /** 1日（＋$margin 秒）たっても申請に付けなかったファイルを消す（申請に付けたファイルはこの一覧に無いので消えない）。 */
    private static function purge_unused(int $user_id, int $margin = 0): void
    {
        $split = ReceiptRules::split_expired(self::uploads($user_id), time() - $margin);
        if ($split['expired'] === []) {
            return;
        }
        $keep = $split['keep'];
        foreach ($split['expired'] as $token => $info) {
            if (!self::delete_file((string) $token, (string) ($info['path'] ?? ''))) {
                $keep[$token] = $info; // 消せなかったものは次の回にもう一度
            }
        }
        update_user_meta($user_id, self::USER_META, $keep);
    }

    /** approvals/ フォルダ（無ければ作り、外から読ませない設定を置く）。 */
    private static function base_dir(): ?string
    {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return null;
        }
        $dir = rtrim((string) $uploads['basedir'], '/') . '/' . self::DIR;
        if (!wp_mkdir_p($dir)) {
            return null;
        }
        if (!is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "# IMS Portal：領収書は /portal/approval/?receipt= を通してだけ渡す\n"
                . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
                . "<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.php')) {
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $dir;
    }
}
