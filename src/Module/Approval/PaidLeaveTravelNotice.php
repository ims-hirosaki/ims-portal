<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Support\Capabilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の決裁完了で通勤交通費を0円にしたことを、スタッフのポータル画面で知らせる（04 §3.1・05 §4.1。5o-3）。
 *
 * 流れ：
 * 1. 有給の決裁完了の連動（PaidLeaveGuard::filter_confirm_linkage）が勤怠フラグを書き換える間だけ、begin()〜end() で「集める」状態にする。
 * 2. 04 が金額の入っていた通勤を0円にすると `ims_travel_commute_zeroed` が来るので、その日付を集める
 *    （もともと0円・通勤の記録が無い日は、上書きしていないので知らせない）。
 * 3. 決裁が確定したら（ims_approval_decided の最終承認。トランザクションのあと）本人のお知らせに足す。
 *    途中で失敗して決裁が戻ったときは、集めた分は捨てる（保存しない）。
 * 4. ダッシュボードの最上部に出す。本人が「確認しました」を押すか、管理者取消で0円が元に戻ったら消す。
 *
 * お知らせはユーザーメタ `_ims_travel_zero_notices` に持つ（形は PaidLeaveTravelNoticeCalculator）。
 */
final class PaidLeaveTravelNotice
{
    public const META = '_ims_travel_zero_notices';

    /** @var array{approval_id:int, user_id:int}|null */
    private static ?array $current = null;

    /** @var array<int, array<string, true>> 申請ID => 0円にした日 */
    private static array $pending = [];

    public static function init(): void
    {
        add_action('ims_travel_commute_zeroed', [self::class, 'collect'], 10, 3);
        add_action('ims_approval_decided', [self::class, 'on_decided'], 10, 2);
        add_action('ims_approval_cancelled', [self::class, 'on_cancelled'], 10, 1);
        add_action('ims_portal_dashboard_top', [self::class, 'render'], 5); // ステータスカードより上
        add_action('rest_api_init', [self::class, 'register_routes']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /** 有給の決裁完了で勤怠フラグを書き換える前に呼ぶ。 */
    public static function begin(int $approval_id, int $user_id): void
    {
        self::$current = ['approval_id' => $approval_id, 'user_id' => $user_id];
        self::$pending[$approval_id] = [];
    }

    public static function end(): void
    {
        self::$current = null;
    }

    public static function collect($user_id, $work_date, $old_amount = 0): void
    {
        if (self::$current !== null && (int) $user_id === self::$current['user_id']) {
            self::$pending[self::$current['approval_id']][(string) $work_date] = true;
        }
    }

    public static function on_decided($approval_id, $log_action): void
    {
        $id = (int) $approval_id;
        $dates = array_keys(self::$pending[$id] ?? []);
        unset(self::$pending[$id]);
        if ($log_action !== ApprovalNotificationBuilder::FINAL_APPROVED || $dates === []) {
            return;
        }
        $row = ApprovalRepository::find($id);
        if ($row === null) {
            return;
        }
        $uid = (int) $row['user_id'];
        update_user_meta($uid, self::META, PaidLeaveTravelNoticeCalculator::add(get_user_meta($uid, self::META, true), $id, $dates, current_time('mysql')));
    }

    /** 管理者取消で0円が元に戻ったので、まだ残っているお知らせは消す。 */
    public static function on_cancelled($approval_id): void
    {
        $row = ApprovalRepository::find((int) $approval_id);
        if ($row !== null) {
            self::dismiss((int) $row['user_id'], (int) $approval_id);
        }
    }

    public static function dismiss(int $user_id, int $approval_id): void
    {
        $list = PaidLeaveTravelNoticeCalculator::normalize(get_user_meta($user_id, self::META, true));
        $next = PaidLeaveTravelNoticeCalculator::remove($list, $approval_id);
        if ($next === $list) {
            return;
        }
        if ($next === []) {
            delete_user_meta($user_id, self::META);
        } else {
            update_user_meta($user_id, self::META, $next);
        }
    }

    public static function register_routes(): void
    {
        register_rest_route('ims/v1', '/approval/notices/(?P<id>\d+)/dismiss', [
            'methods'             => 'POST',
            'callback'            => static function (\WP_REST_Request $request): \WP_REST_Response {
                self::dismiss(get_current_user_id(), (int) $request->get_param('id'));
                return new \WP_REST_Response(['ok' => true], 200);
            },
            'permission_callback' => static fn(): bool => Capabilities::can_use_portal(),
        ]);
    }

    public static function render(): void
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }
        $list = PaidLeaveTravelNoticeCalculator::normalize(get_user_meta($user_id, self::META, true));
        if ($list === []) {
            return;
        }
        $year = current_time('Y');
        ?>
        <div class="ap-zero-notices">
            <?php foreach ($list as $n) : ?>
                <?php $ym = SalaryCycleSettings::year_month_for_date($n['dates'][0]); ?>
                <div class="ap-zero-notice" role="status" data-approval-id="<?php echo esc_attr((string) $n['approval_id']); ?>">
                    <p class="ap-zero-notice-text"><?php echo esc_html(PaidLeaveTravelNoticeCalculator::message($n['dates'], $year)); ?></p>
                    <span class="ap-zero-notice-actions">
                        <a href="<?php echo esc_url(home_url('/portal/attendance/?tab=travel&ym=' . rawurlencode($ym))); ?>"><?php esc_html_e('交通費を見る', 'ims-portal'); ?></a>
                        <button type="button" class="ap-zero-notice-close" data-dismiss><?php esc_html_e('確認しました', 'ims-portal'); ?></button>
                    </span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /** お知らせがある人のダッシュボードだけ、「確認しました」の JS を読み込む（CSS は approval-dashboard.css）。 */
    public static function enqueue(): void
    {
        if (!\IMS\Core\Router::is_dashboard_request() || PaidLeaveTravelNoticeCalculator::normalize(get_user_meta(get_current_user_id(), self::META, true)) === []) {
            return;
        }
        wp_enqueue_script('ims-approval-notice', IMS_PORTAL_URL . 'assets/js/approval-notice.js', ['ims-portal-js'], IMS_PORTAL_VERSION, true);
    }
}
