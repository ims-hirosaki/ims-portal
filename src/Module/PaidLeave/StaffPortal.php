<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員本人の画面（09 §5.1。Phase 5z-8）。
 *
 * ・勤怠画面（/portal/attendance/）に「有給」タブを足す。03 は 09 を知らないので、03 のフィルタ
 *   `ims_attendance_extra_tabs` とアクション `ims_attendance_tab_render` で寄与する。
 * ・ダッシュボードに「有給」タイルを足し、残日数をバッジで出す（`ims_portal_register_tile`）。
 * 見るだけ。本人の分だけを出す（get_current_user_id）。
 */
final class StaffPortal
{
    public const TAB = 'paid_leave';

    public static function init(): void
    {
        add_filter('ims_attendance_extra_tabs', [self::class, 'add_tab']);
        add_action('ims_attendance_tab_render', [self::class, 'render_tab'], 10, 3);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 25);
        add_action('ims_portal_register_tile', [self::class, 'register_tile']);
    }

    /** @param array<string, string> $tabs */
    public static function add_tab(array $tabs): array
    {
        $tabs[self::TAB] = __('有給', 'ims-portal');
        return $tabs;
    }

    public static function enqueue(): void
    {
        if (get_query_var('ims_portal_page') !== 'attendance') {
            return;
        }
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        if ($tab === self::TAB) {
            wp_enqueue_style('ims-paid-leave-staff', IMS_PORTAL_URL . 'assets/css/paid-leave-staff.css', ['ims-attendance-grid'], IMS_PORTAL_VERSION);
        }
    }

    public static function register_tile(string $registry_class): void
    {
        $registry_class::add([
            'id'       => 'paid_leave',
            'label'    => __('有給', 'ims-portal'),
            'icon'     => '',
            'url'      => '/portal/attendance/?tab=' . self::TAB,
            'desc'     => __('残日数・有効期限・取得の履歴', 'ims-portal'),
            'priority' => 22, // 「月次勤怠表」（20）の次、「月次勤怠の承認」（25）の前
            'caps'     => ['ims_use_portal'],
            'badge'    => static function (int $user_id): ?array {
                $user = get_userdata($user_id);
                if (!$user || (string) PaidLeaveSettings::get()['start_date'] === '') {
                    return null;
                }
                return StaffLeaveSummary::tile_badge(PaidLeaveStatusService::for_users([$user], current_time('Y-m-d'))[$user_id]);
            },
        ]);
    }

    /** 03 の勤怠画面の「有給」タブの中身。 */
    public static function render_tab($tab, $user_id, $year_month = ''): void
    {
        if ($tab !== self::TAB) {
            return;
        }
        $uid  = (int) $user_id;
        $user = get_userdata($uid);
        if (!$user || $uid !== get_current_user_id()) {
            return;
        }
        $today    = current_time('Y-m-d');
        $settings = PaidLeaveSettings::get();
        $status   = PaidLeaveStatusService::for_users([$user], $today)[$uid];
        $daily    = (float) get_user_meta($uid, 'scheduled_work_hours', true) ?: 8.0;
        $due      = DueGrantCalculator::due($status['terms'], $daily, $settings, $status['grants'], $today);
        $v        = StaffLeaveSummary::build($status, $settings, $due, $today);
        ?>
        <section class="pl-staff" aria-label="<?php esc_attr_e('有給', 'ims-portal'); ?>">
            <?php if (!$v['started']) : ?>
                <p class="pl-staff-empty">有給の残日数は、まだポータルで管理していません。残日数は人事担当者に確認してください。</p>
            <?php else : ?>
            <div class="pl-staff-cards">
                <div class="pl-staff-card is-main">
                    <span class="pl-staff-label">いまの残日数</span>
                    <strong class="pl-staff-big<?php echo $v['negative'] ? ' is-negative' : ''; ?>"><?php echo esc_html($v['remaining']); ?></strong>
                    <?php if ($v['retired']) : ?><small>退職日を過ぎたため、有給はなくなりました。</small><?php endif; ?>
                    <?php if ($v['negative']) : ?><small>残日数を超えて取っています。次に付与される有給から差し引きます。</small><?php endif; ?>
                    <?php if ($v['scheduled'] !== null) : ?><small>このほか、決裁済みでこれから取る予定の有給が <?php echo esc_html($v['scheduled']); ?> あります（取った日に残日数から引きます）。</small><?php endif; ?>
                </div>
                <div class="pl-staff-card">
                    <span class="pl-staff-label">有効期限</span>
                    <?php if ($v['expiry'] !== null) : ?>
                        <strong><?php echo esc_html(self::date_label($v['expiry']['date'])); ?></strong>
                        <small>この日を過ぎると <?php echo esc_html($v['expiry']['amount']); ?> が消えます。有給は付与日から2年で消えます。</small>
                    <?php else : ?><strong>—</strong><?php endif; ?>
                </div>
                <div class="pl-staff-card">
                    <span class="pl-staff-label">次の付与</span>
                    <?php if ($v['pending'] !== []) : ?>
                        <strong><?php echo esc_html(self::date_label($v['pending'][0])); ?></strong>
                        <small>この日の付与は、人事担当者が確認しています。</small>
                    <?php elseif ($v['next_grant'] !== null) : ?>
                        <strong><?php echo esc_html(self::date_label($v['next_grant'])); ?>（見込み）</strong>
                        <small>日数は付与されてから表示します。</small>
                    <?php else : ?><strong>—</strong><?php endif; ?>
                </div>
                <div class="pl-staff-card">
                    <span class="pl-staff-label">時間休</span>
                    <strong>あと <?php echo (int) $v['hourly']['remaining']; ?>時間</strong>
                    <small>時間休は1年で <?php echo (int) $v['hourly']['limit']; ?>時間（5日分）まで取れます。</small>
                </div>
            </div>

            <?php if ($v['five'] !== null) : $f = $v['five']; ?>
                <div class="pl-staff-five is-<?php echo esc_attr($f['state']); ?>">
                    <?php if ($f['state'] === 'met') : ?>
                        <p>年5日の取得：<strong><?php echo esc_html($f['taken']); ?>日 取得済み</strong>（<?php echo esc_html(self::date_label($f['end'])); ?>まで）。ありがとうございます。</p>
                    <?php else : ?>
                        <p>年5日の取得：<strong>あと <?php echo esc_html($f['shortfall']); ?>日 取ってください</strong>（期限：<?php echo esc_html(self::date_label($f['end'])); ?>）。
                            いま <?php echo esc_html($f['taken']); ?>日 / <?php echo esc_html($f['required']); ?>日。</p>
                        <p class="pl-staff-note">10日以上の有給が付与された人は、1年のうちに5日取ることが法律で決まっています。全日・半日の有給が数に入ります（時間休は入りません）。</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="pl-staff-history">
                <div>
                    <h3>付与</h3>
                    <table class="pl-staff-table">
                        <thead><tr><th>付与日</th><th>日数</th><th>有効期限</th></tr></thead>
                        <tbody>
                        <?php if ($v['grants'] === []) : ?><tr><td colspan="3">まだありません。</td></tr><?php endif; ?>
                        <?php foreach ($v['grants'] as $g) : ?>
                            <tr>
                                <td><?php echo esc_html(self::date_label($g['date'])); ?><small><?php echo esc_html($g['type']); ?></small></td>
                                <td><?php echo esc_html($g['amount']); ?></td>
                                <td><?php echo $g['expires_on'] !== '' ? esc_html(self::date_label($g['expires_on'])) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div>
                    <h3>取得</h3>
                    <table class="pl-staff-table">
                        <thead><tr><th>日付</th><th>区分</th></tr></thead>
                        <tbody>
                        <?php if ($v['usages'] === []) : ?><tr><td colspan="2">まだありません。</td></tr><?php endif; ?>
                        <?php foreach ($v['usages'] as $u) : ?>
                            <tr class="<?php echo $u['scheduled'] ? 'is-scheduled' : ''; ?>">
                                <td><?php echo esc_html(self::date_label($u['date'])); ?><?php echo $u['scheduled'] ? '<small>予定</small>' : ''; ?></td>
                                <td><?php echo esc_html($u['label']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <p class="pl-staff-note">有給を取るときは「申請・承認」から有給休暇の申請をしてください。決裁されると、ここに反映されます。
                数字が違うと思ったときは、人事担当者に確認してください。</p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function date_label(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false || $date === '' ? $date : date('Y年n月j日', $ts);
    }
}
