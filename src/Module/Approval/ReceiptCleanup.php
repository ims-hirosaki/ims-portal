<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * アップロードしただけで申請に付けなかった領収書を、1日1回まとめて消す（05 §2.4。Phase 5ab-8・修正管理表 A33）。
 *
 * それまでは「本人が次にアップロードしたとき」にしか消しておらず、もう使わない人の分が残り続けていた。
 * 消すのは、アップロードしただけの一覧に残っている（＝一度も申請に付けていないか、下書きから外した）ファイルだけ。
 * フォルダの中を探して「どの申請にも無い」ものを消すことはしない。差し戻しのあとに差し替えた前の領収書のように、
 * 提出したことのあるファイルまで消してしまうおそれがあるため。
 */
final class ReceiptCleanup
{
    public const HOOK = 'ims_approval_receipt_cleanup';

    public static function init(): void
    {
        add_action(self::HOOK, [ReceiptStore::class, 'purge_all_unused']);
        add_action('init', [self::class, 'schedule']);
        register_deactivation_hook(IMS_PORTAL_FILE, [self::class, 'unschedule']);
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }
}
