<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Timecard\Settings as TimecardSettings;
use IMS\Support\Google\ChatNotifier;
use IMS\Support\Google\ChatRetryTarget;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 退勤打刻のときの残業時間のずれのアラート（05 §3.3／02 §3.3。5n-2）。
 *
 * ・02 の退勤打刻（ims_timecard_clocked_out。新しく押した退勤だけ。打刻の修正・追加では送らない）で動く。
 * ・その人・その勤務日に決裁完了の残業申請があれば、予定終了と退勤打刻を比べる（複数あれば予定終了がいちばん遅いもの）。
 *   ずれの大きさがしきい値（02 の打刻設定）以上なら、申請者と承認者全員の名前を書いて Chat に1回送る。
 * ・送り先は 02 の打刻設定「残業アラートの通知先」。未設定なら稟議の通知先（残業申請の種類ごと→共通）に送る。
 *   どちらも無ければ送らない（記録だけ残す）。
 * ・送ったかどうかにかかわらず、承認ログに出すために '_divergence_alert' を記録する（§5.1.2・§5.2.2）。
 * ・ベストエフォート：打刻はすでに保存済み。ここで何が起きても打刻の画面には返さない。再送は ChatNotifier（WP-Cron・最大3回）。
 */
final class OvertimeDivergenceAlert
{
    public static function init(): void
    {
        ChatNotifier::init();
        add_filter(ChatNotifier::RESOLVE_FILTER, [self::class, 'resolve_retry_webhook'], 10, 3);
        add_action('ims_timecard_clocked_out', [self::class, 'on_clocked_out'], 20, 4);
    }

    public static function on_clocked_out($user_id, $work_date, $punched_at, $log_id = 0): void
    {
        try {
            self::check((int) $user_id, (string) $work_date, (string) $punched_at);
        } catch (\Throwable $e) {
            error_log('[IMS Portal] 残業時間のずれの確認でエラーが起きました（打刻は保存されています）：' . $e->getMessage());
        }
    }

    /** @return string|null 記録した通知の結果（NOTIFIED_*）。ずれが無い・対象外なら null。 */
    public static function check(int $user_id, string $work_date, string $punched_at): ?string
    {
        $rows = ApprovalRepository::confirmed_overtime_for($user_id, $work_date);
        if ($rows === []) {
            return null;
        }
        $details   = ApprovalRepository::details_for(array_keys($rows));
        $threshold = OvertimeDivergence::threshold();
        $compares  = [];
        foreach ($rows as $id => $r) {
            $c = OvertimeDivergenceCalculator::compare($details[$id]['input'] ?? [], $punched_at, $threshold);
            if ($c !== null) {
                $compares[$id] = $c;
            }
        }
        $pick = OvertimeDivergenceCalculator::pick_latest($compares);
        if ($pick === null || !$pick[1]['divergent']) {
            return null;
        }
        [$id, $c] = $pick;

        $names = [ApprovalViewParts::user_name($user_id)];
        foreach ((array) ($details[$id]['steps'] ?? []) as $step) {
            if (empty($step['skipped']) && (int) ($step['approver_id'] ?? 0) > 0) {
                $names[] = ApprovalViewParts::user_name((int) $step['approver_id']);
            }
        }
        $text = ApprovalNotificationBuilder::divergence([
            'recipients' => $names,
            'applicant'  => $names[0],
            'date'       => $c['date'],
            'planned'    => OvertimeDivergenceCalculator::time_label($c['date'], $c['planned_end']),
            'clock_out'  => OvertimeDivergenceCalculator::time_label($c['date'], (string) $c['clock_out']),
            'diff'       => OvertimeDivergenceCalculator::diff_label((int) $c['diff']),
        ]);

        $url = self::webhook((int) $rows[$id]['approval_type_id']);
        if ($url === '') {
            $notified = OvertimeDivergenceCalculator::NOTIFIED_NO_ROOM;
        } else {
            // 再送の予約には URL ではなく「どの申請の種類か」だけを入れる（A20）
            $target   = ChatRetryTarget::make(ChatRetryTarget::OVERTIME_DIVERGENCE, (int) $rows[$id]['approval_type_id']);
            $notified = ChatNotifier::notify($url, $text, $target) ? OvertimeDivergenceCalculator::NOTIFIED_SENT : OvertimeDivergenceCalculator::NOTIFIED_RETRYING;
        }
        ApprovalRepository::add_divergence_alert($id, OvertimeDivergenceCalculator::alert_record($c, $threshold, $notified, current_time('mysql')));
        return $notified;
    }

    /**
     * 再送の直前に、残業アラートの通知先 URL を設定から取り直す（ChatNotifier::RESOLVE_FILTER。A20）。
     *
     * @param mixed $url
     * @param mixed $kind
     * @param mixed $id
     */
    public static function resolve_retry_webhook($url, $kind, $id): string
    {
        if ($kind !== ChatRetryTarget::OVERTIME_DIVERGENCE) {
            return (string) $url;
        }
        return self::webhook((int) $id);
    }

    /** 02 の打刻設定の通知先 → 無ければ稟議の通知先（残業申請の種類ごと → 共通）。 */
    private static function webhook(int $type_id): string
    {
        $url = class_exists(TimecardSettings::class) ? TimecardSettings::chat_webhook_url() : '';
        return $url !== '' ? $url : ApprovalNotifySettings::webhook_for($type_id);
    }
}
