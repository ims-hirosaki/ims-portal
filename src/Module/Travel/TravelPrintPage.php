<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\MonthlySummaryCalculator;
use IMS\Module\Attendance\MonthlySummaryRepository;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Module\User\EmployeeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 印刷用の交通費・車両借り上げ明細（04 §4.2「PDF 出力：事業カラー付きの交通費・借上げ明細シートを印刷用レイアウトで出力」。4l）。
 *
 * 03 の印刷用勤務表（AttendancePrintPage）と同じ方式：PDFをサーバーで作らず、1人1ページ（A4縦）の印刷用ページを
 * 表示し、ブラウザの「印刷 → PDFとして保存」でPDFにする。
 *
 * 出力できるのは「確定済み」（confirmed）の月度だけ（§4.2「`confirmed` データのみ」）。
 * ・user_id を指定 … その社員1人分。MonthlySummaryService::can_view_month() で閲覧できる社員のみ（approver は担当のみ）。
 * ・user_id を省略 … その月が確定済みの社員全員分。最終承認できる権限（人事管理担当者以上）に限る（弥生CSV・勤務表と同じ）。
 */
final class TravelPrintPage
{
    public const ACTION = 'ims_travel_print';
    private const NONCE = 'ims_travel_print';
    private const CAP   = 'ims_approve';

    public static function init(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
        add_filter('ims_wp_admin_limited_access', [self::class, 'limited_access'], 10, 2);
    }

    /**
     * approver は wp-admin に入れない（00 §4.3）が、勤務表の確認から開く1人分の印刷だけは通す
     * （03 の印刷用勤務表と同じ。ユーザー確認済みの例外の範囲内）。印刷できる社員・月度は handle() の権限チェックで絞る
     * （担当する社員の確定済みの月度だけ。全員分は人事管理担当者以上のみ）。
     *
     * @param array{pages: array<int, string>, actions: array<int, string>} $allow
     * @return array{pages: array<int, string>, actions: array<int, string>}
     */
    public static function limited_access(array $allow, \WP_User $user): array
    {
        if (!$user->has_cap(self::CAP)) {
            return $allow;
        }
        $allow['actions'] = array_merge($allow['actions'] ?? [], [self::ACTION]);
        return $allow;
    }

    /** 印刷用ページのURL。$user_id = 0 は確定済み全員分。 */
    public static function url(string $year_month, int $user_id = 0): string
    {
        $args = ['action' => self::ACTION, 'ym' => $year_month];
        if ($user_id > 0) {
            $args['user_id'] = $user_id;
        }
        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), self::NONCE);
    }

    public static function handle(): void
    {
        if (!current_user_can(self::CAP)) {
            self::deny();
        }
        check_admin_referer(self::NONCE);

        $actor_id   = get_current_user_id();
        $year_month = sanitize_text_field(wp_unslash($_GET['ym'] ?? ''));
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            wp_die(esc_html__('対象年月の形式が正しくありません。', 'ims-portal'), '', ['response' => 400]);
        }

        $user_id = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
        if ($user_id > 0) {
            $user = get_userdata($user_id);
            if (!$user || !MonthlySummaryService::can_view_month($actor_id, $user_id)) {
                self::deny();
            }
            $targets = self::is_confirmed($user_id, $year_month) ? [$user] : [];
        } else {
            if (!MonthlySummaryService::can_final_approve()) {
                self::deny();
            }
            $targets = self::confirmed_employees($year_month);
        }

        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        self::render_document($year_month, $targets, $user_id === 0);
        exit;
    }

    /** 管理者の「勤務表の確認」の見出しに出すボタン（確定済みの月度だけ）。 */
    public static function render_button(int $user_id, string $year_month): void
    {
        if (!self::is_confirmed($user_id, $year_month)) {
            return;
        }
        ?>
        <a class="button button-small" href="<?php echo esc_url(self::url($year_month, $user_id)); ?>" target="_blank" rel="noopener">交通費の明細を印刷・PDF保存</a>
        <?php
    }

    public static function is_confirmed(int $user_id, string $year_month): bool
    {
        $summary = MonthlySummaryRepository::find($user_id, $year_month);
        return $summary !== null && (string) $summary['status'] === MonthlySummaryCalculator::CONFIRMED;
    }

    /** @return array<int, \WP_User> 指定年月が確定済みの社員（退職者を含む。社員番号順）。 */
    private static function confirmed_employees(string $year_month): array
    {
        $targets = [];
        foreach (EmployeeRepository::list_employees(true) as $u) {
            if (self::is_confirmed($u->ID, $year_month)) {
                $targets[(string) get_user_meta($u->ID, 'employee_code', true) . "\0" . $u->ID] = $u;
            }
        }
        ksort($targets, SORT_STRING);
        return array_values($targets);
    }

    /** @param array<int, \WP_User> $targets */
    private static function render_document(string $year_month, array $targets, bool $is_batch): void
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        $title = sprintf('交通費・車両借り上げ明細 %d年%d月分', $year, $month);
        $css   = static fn(string $file): string => IMS_PORTAL_URL . 'assets/css/' . $file . '?ver=' . rawurlencode(IMS_PORTAL_VERSION);
        ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title); ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Shippori+Mincho:wght@600;700&family=Zen+Kaku+Gothic+New:wght@400;500;700&display=swap">
<link rel="stylesheet" href="<?php echo esc_url($css('ims-tokens.css')); ?>">
<link rel="stylesheet" href="<?php echo esc_url($css('attendance-print.css')); ?>">
<link rel="stylesheet" href="<?php echo esc_url($css('travel-print.css')); ?>">
</head>
<body class="ap-print tp-print">
<div class="ap-toolbar">
    <button type="button" class="ap-print-btn" onclick="window.print()">印刷する／PDFとして保存</button>
    <p class="ap-toolbar-note">
        印刷の画面で「送信先」を「PDFに保存」にすると、PDFファイルとして保存できます。
        用紙は「A4」「縦向き」、「背景のグラフィック」をオンにしてください（事業の色が印刷されます）。
    </p>
</div>
<?php if ($targets === []) : ?>
    <p class="ap-empty">
        <?php echo esc_html($is_batch ? 'この月に確定済みの社員はいません。' : '確定済みの月だけ印刷できます。この月はまだ確定していません。'); ?>
    </p>
<?php endif; ?>
<?php foreach ($targets as $user) : ?>
    <?php self::render_sheet($user, $year_month); ?>
<?php endforeach; ?>
</body>
</html>
        <?php
    }

    private static function render_sheet(\WP_User $user, string $year_month): void
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        $period = SalaryCycleSettings::period_for_year_month($year_month);
        $mode   = CalcSettings::rounding_mode();
        $code   = (string) get_user_meta($user->ID, 'employee_code', true);
        $summary = MonthlySummaryRepository::find($user->ID, $year_month);

        $businesses = [];
        foreach (BusinessRepository::all(true) as $b) {
            $businesses[(int) $b['business_id']] = ['id' => (int) $b['business_id'], 'name' => (string) $b['business_name'], 'color' => (string) $b['color_code']];
        }

        $commutes = ExpenseRepository::commutes_in_range($user->ID, $period['start'], $period['end']);
        $vehicles = ExpenseRepository::vehicles_in_range($user->ID, $period['start'], $period['end']);

        // 通勤は記録のある日だけを日付順に（0円処理の理由は勤怠フラグが必要だが、印刷では「0円処理」とだけ書く）
        $rows      = array_values(array_filter(
            TravelTabCalculator::rows($period['start'], $period['end'], $commutes, $businesses, [], $mode),
            static fn(array $r): bool => $r['record'] !== null
        ));
        $groups    = VehicleTabCalculator::groups($vehicles, $businesses, $mode);
        $by_commute = StatementExpensesCalculator::by_business(array_values($commutes), $businesses);
        $by_vehicle = StatementExpensesCalculator::by_business($vehicles, $businesses);
        $yen = static fn(int $n): string => number_format($n) . '円';
        ?>
<section class="tp-sheet">
    <header class="tp-head">
        <h1 class="tp-title"><?php echo esc_html(sprintf('交通費・車両借り上げ明細　%d年%d月分', $year, $month)); ?></h1>
        <dl class="ap-meta">
            <div><dt>社員番号</dt><dd><?php echo esc_html($code !== '' ? $code : '—'); ?></dd></div>
            <div><dt>氏名</dt><dd><?php echo esc_html($user->display_name); ?></dd></div>
            <div><dt>対象期間</dt><dd><?php echo esc_html(date('Y年n月j日', strtotime($period['start'])) . ' 〜 ' . date('n月j日', strtotime($period['end']))); ?></dd></div>
            <div><dt>状態</dt><dd><?php echo esc_html(MonthlySummaryCalculator::label(MonthlySummaryCalculator::CONFIRMED)); ?></dd></div>
        </dl>
    </header>

    <h2 class="tp-h2">交通費（通勤）</h2>
    <table class="tp-table">
        <thead><tr><th>月日</th><th>内容</th><th class="tp-num">距離(km)</th><th class="tp-num">金額</th><th>事業</th></tr></thead>
        <tbody>
        <?php if ($rows === []) : ?>
            <tr><td colspan="5" class="tp-muted">この月の記録はありません。</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r) : ?>
            <tr>
                <td class="tp-bar"<?php echo $r['business'] !== null ? ' style="box-shadow: inset 4px 0 0 ' . esc_attr($r['business']['color']) . ';"' : ''; ?>><?php echo esc_html((int) substr($r['date'], 5, 2) . '/' . (int) substr($r['date'], 8, 2) . '（' . TravelTabCalculator::weekday_label($r['weekday']) . '）'); ?></td>
                <td><?php echo esc_html($r['content'] . ($r['is_zero'] ? '　※0円処理' : '')); ?></td>
                <td class="tp-num"><?php echo (int) $r['distance']; ?></td>
                <td class="tp-num"><?php echo esc_html($yen((int) $r['amount'])); ?></td>
                <td><?php if ($r['business'] !== null) : ?><span class="tp-dot" style="background:<?php echo esc_attr($r['business']['color']); ?>;"></span><?php echo esc_html($r['business']['name']); ?><?php else : ?>（未設定）<?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="3">交通費の合計</th><td class="tp-num"><?php echo esc_html($yen($by_commute['total'])); ?></td><td></td></tr></tfoot>
    </table>

    <h2 class="tp-h2">車両借り上げ</h2>
    <?php if ($groups['groups'] === []) : ?>
        <p class="tp-muted">この月の記録はありません。</p>
    <?php endif; ?>
    <?php foreach ($groups['groups'] as $g) : ?>
        <table class="tp-table tp-group">
            <caption><span class="tp-dot" style="background:<?php echo esc_attr($g['business']['color']); ?>;"></span><?php echo esc_html($g['business']['name']); ?></caption>
            <thead><tr><th>月日</th><th>出発地</th><th>目的地</th><th class="tp-num">距離(km)</th><th>往復</th><th class="tp-num">金額</th></tr></thead>
            <tbody>
            <?php foreach ($g['rows'] as $r) : ?>
                <tr>
                    <td><?php echo esc_html((int) substr($r['date'], 5, 2) . '/' . (int) substr($r['date'], 8, 2)); ?></td>
                    <td><?php echo esc_html($r['from']); ?></td>
                    <td><?php echo esc_html($r['to']); ?></td>
                    <td class="tp-num"><?php echo (int) $r['distance']; ?></td>
                    <td><?php echo $r['is_round'] ? '往復' : '片道'; ?></td>
                    <td class="tp-num"><?php echo esc_html($yen($r['amount'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><th colspan="5">小計（<?php echo (int) $g['count']; ?>件）</th><td class="tp-num"><?php echo esc_html($yen($g['subtotal'])); ?></td></tr></tfoot>
        </table>
    <?php endforeach; ?>

    <h2 class="tp-h2">事業別のまとめ</h2>
    <table class="tp-table tp-summary">
        <thead><tr><th>事業</th><th class="tp-num">交通費（通勤）</th><th class="tp-num">車両借り上げ</th><th class="tp-num">合計</th></tr></thead>
        <tbody>
        <?php foreach (self::merge_summary($by_commute, $by_vehicle) as $m) : ?>
            <tr>
                <td><?php if ($m['color'] !== null) : ?><span class="tp-dot" style="background:<?php echo esc_attr($m['color']); ?>;"></span><?php endif; ?><?php echo esc_html($m['name']); ?></td>
                <td class="tp-num"><?php echo esc_html($yen($m['commute'])); ?></td>
                <td class="tp-num"><?php echo esc_html($yen($m['vehicle'])); ?></td>
                <td class="tp-num"><?php echo esc_html($yen($m['commute'] + $m['vehicle'])); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>合計</th><td class="tp-num"><?php echo esc_html($yen($by_commute['total'])); ?></td><td class="tp-num"><?php echo esc_html($yen($by_vehicle['total'])); ?></td><td class="tp-num"><?php echo esc_html($yen($by_commute['total'] + $by_vehicle['total'])); ?></td></tr></tfoot>
    </table>

    <p class="ap-foot">
        最終承認：<?php echo esc_html(self::stamp($summary['final_approved_by'] ?? null, $summary['final_approved_at'] ?? null)); ?>
        　／　出力日時：<?php echo esc_html(current_time('Y年n月j日 H:i')); ?>
    </p>
</section>
        <?php
    }

    /**
     * 通勤・車両借り上げの事業別集計を、事業ごとの1行にまとめる（並びは通勤の並び → 借り上げにだけある事業）。
     *
     * @param array{rows: array<int, array<string, mixed>>} $commute
     * @param array{rows: array<int, array<string, mixed>>} $vehicle
     * @return array<int, array{name:string, color:?string, commute:int, vehicle:int}>
     */
    public static function merge_summary(array $commute, array $vehicle): array
    {
        $by = [];
        foreach (['commute' => $commute, 'vehicle' => $vehicle] as $kind => $block) {
            foreach ($block['rows'] as $r) {
                $key = $r['name'];
                $by[$key] ??= ['name' => $r['name'], 'color' => $r['color'], 'commute' => 0, 'vehicle' => 0];
                $by[$key][$kind] += (int) $r['amount'];
            }
        }
        return array_values($by);
    }

    private static function stamp($user_id, $datetime): string
    {
        if ($datetime === null || $datetime === '') {
            return '—';
        }
        $when = date('Y年n月j日 H:i', strtotime((string) $datetime));
        $user = $user_id !== null && (int) $user_id > 0 ? get_userdata((int) $user_id) : false;
        return ($user ? $user->display_name . '　' : '') . $when;
    }

    private static function deny(): void
    {
        wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
    }
}
