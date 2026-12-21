<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Support\ApproverRoleCheck;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ダッシュボード（`/portal/`）連携（3m）。
 *
 * core を改修せず、ims_portal_register_tile フックで「月次勤怠表」タイルを自己登録する
 * （00_portal.md §3.2.4 の「月次勤務表」タイル。名称はユーザー指定により「月次勤怠表」とした）。
 * 3a〜3lではこのタイルが未登録で、ポータルから /portal/attendance/ へ入る導線が無かった。
 *
 * 3m-2：未提出バッジ（§3.2.4「月末が近く未提出の場合に警告バッジ」）。段階の判定は
 * SubmissionReminderCalculator（純粋関数）に任せ、ここは対象月の状態を集めるだけにする。
 * 対象は今日が属する月と、その前の2か月（提出期限を過ぎて未提出のまま残っている月を拾うため）。
 * 勤怠の記録が1日も無い月（運用開始前・入社前など）は対象外。
 */
final class DashboardIntegration
{
    public static function init(): void
    {
        add_action('ims_portal_register_tile', [self::class, 'register_tile']);
        add_filter('ims_portal_summary_contribute', [self::class, 'contribute_summary'], 10, 2);
    }

    public static function register_tile(string $registry_class): void
    {
        $registry_class::add([
            'id'       => 'attendance',
            'label'    => __('月次勤怠表', 'ims-portal'),
            'icon'     => '',
            'url'      => '/portal/attendance/',
            'desc'     => __('月次の勤怠入力・提出', 'ims-portal'),
            'priority' => 20, // §3.2.4 の一覧で「打刻」（10）の次
            'caps'     => ['ims_use_portal'],
            'badge'    => [self::class, 'badge'],
        ]);

        // 3p-3：approver 以上向けの「月次勤怠の承認」タイル（00 §4.3 の例外で開放した
        // wp-admin の 勤怠管理 > 月次提出状況 への入口。approver はここからしか辿れないため）。
        $registry_class::add([
            'id'       => 'attendance_approval',
            'label'    => __('月次勤怠の承認', 'ims-portal'),
            'icon'     => '',
            'url'      => self::admin_path_from_home('admin.php?page=' . AdminMenu::ATTENDANCE_PARENT),
            'desc'     => __('担当する社員の月次勤怠のチェック承認', 'ims-portal'),
            'priority' => 25, // 「月次勤怠表」（20）の次
            'caps'     => ['ims_approve'],
            'badge'    => static function (int $user_id): ?array {
                return MonthlyApprovalQueueCalculator::tile_badge(self::pending_approval_count($user_id));
            },
        ]);
    }

    /**
     * 🔔 への寄与（5x-3。00 §3.3）：月次勤怠の承認待ちの件数。押したときは 勤怠管理 > 月次提出状況 を開く
     * （稟議の承認待ち・差し戻し（order 10）の次、打刻漏れ（30）より先）。
     */
    public static function contribute_summary(array $summary, int $user_id): array
    {
        if ($user_id <= 0 || !user_can($user_id, 'ims_approve') || UserRepository::is_retired($user_id)) {
            return $summary;
        }
        if (!isset($summary['badge_count']) || !is_array($summary['badge_count'])) {
            $summary['badge_count'] = [];
        }
        $summary['badge_count']['attendance_approval'] = self::pending_approval_count($user_id);
        $summary['badge_links']['attendance_approval'] = [
            'url'   => admin_url('admin.php?page=' . AdminMenu::ATTENDANCE_PARENT),
            'order' => 20,
        ];
        return $summary;
    }

    /** @var array<int, int> 1回の表示の中で何度も数えないためのキャッシュ */
    private static array $pending_cache = [];

    /**
     * 月次勤怠の承認待ちの件数（5x-3）。判定は MonthlyApprovalQueueCalculator。
     */
    public static function pending_approval_count(int $user_id): int
    {
        if (isset(self::$pending_cache[$user_id])) {
            return self::$pending_cache[$user_id];
        }
        $user = get_userdata($user_id);
        if (!$user || !$user->has_cap('ims_approve') || UserRepository::is_retired($user_id)) {
            return self::$pending_cache[$user_id] = 0;
        }
        $ok   = [];
        $rows = [];
        foreach (MonthlySummaryRepository::awaiting_approval() as $r) {
            $first = (int) UserRepository::get_first_approver_id($r['user_id']);
            if ($first > 0 && !isset($ok[$first])) {
                $ok[$first] = UserRepository::approver_problem($first, ApproverRoleCheck::FIRST) === null;
            }
            $rows[] = $r + ['first_id' => $first, 'first_ok' => $first > 0 && $ok[$first]];
        }
        return self::$pending_cache[$user_id] = MonthlyApprovalQueueCalculator::pending_count(
            $rows,
            $user_id,
            true,
            $user->has_cap('ims_run_closing') // 最終承認の権限（MonthlySummaryService::can_final_approve と同じ）
        );
    }

    /**
     * wp-admin の画面URLを、タイルの url（home_url() に渡す相対パス）の形にする。
     * DashboardPage は home_url($tile['url']) でリンクを作るため、WordPress 本体を
     * サブディレクトリに置いている場合（siteurl と home が違う場合）でも正しい先になるようにする。
     */
    private static function admin_path_from_home(string $path): string
    {
        $admin = admin_url($path);
        $home  = untrailingslashit(home_url());
        if (str_starts_with($admin, $home)) {
            return substr($admin, strlen($home));
        }
        return '/wp-admin/' . ltrim($path, '/'); // 通常ここには来ない（別ドメインの管理画面など）
    }

    /** 前の何か月までさかのぼって未提出を確認するか。 */
    private const LOOKBACK_MONTHS = 2;

    /**
     * @return array{text:string, tone:string}|null
     */
    public static function badge(int $user_id): ?array
    {
        if (UserRepository::is_retired($user_id)) {
            return null;
        }

        $today   = current_time('Y-m-d');
        $current = SalaryCycleSettings::year_month_for_date($today);
        [$year, $month] = array_map('intval', explode('-', $current));

        $levels = [];
        for ($offset = 0; $offset <= self::LOOKBACK_MONTHS; $offset++) {
            $ym     = date('Y-m', mktime(0, 0, 0, $month - $offset, 1, $year));
            $period = SalaryCycleSettings::period_for_year_month($ym);
            if ($period['start'] > $today) {
                continue;
            }
            if (!DailyAttendanceRepository::has_any_in_range($user_id, $period['start'], $period['end'])) {
                continue;
            }
            $levels[] = SubmissionReminderCalculator::level(
                $today,
                $period['deadline'],
                MonthlySummaryService::current_status($user_id, $ym)
            );
        }

        $tone = SubmissionReminderCalculator::worst($levels);
        return $tone === null ? null : ['text' => __('未提出', 'ims-portal'), 'tone' => $tone];
    }
}
