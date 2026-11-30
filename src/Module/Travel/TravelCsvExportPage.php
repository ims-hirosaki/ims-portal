<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\MonthlySummaryCalculator;
use IMS\Module\Attendance\MonthlySummaryService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 交通費・車両借り上げのCSVダウンロード（04 §4.2。4k）。
 *
 * ボタンは「勤怠管理 > 月次提出状況」のダウンロード欄に出す（03 が `ims_monthly_submissions_downloads` を呼ぶ）。
 * 権限は弥生CSVと同じ（最終承認できる＝人事管理担当者以上）。確定済みの社員分だけを出力する。
 */
final class TravelCsvExportPage
{
    private const NONCE = 'ims_monthly_travel_csv';

    public static function init(): void
    {
        add_action('admin_post_ims_monthly_travel_csv', [self::class, 'handle']);
        add_action('ims_monthly_submissions_downloads', [self::class, 'render_buttons']);
    }

    public static function handle(): void
    {
        check_admin_referer(self::NONCE);
        if (!MonthlySummaryService::can_final_approve()) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }

        $year_month = sanitize_text_field(wp_unslash($_GET['year_month'] ?? ''));
        $type       = sanitize_key(wp_unslash($_GET['type'] ?? ''));
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month) || !in_array($type, [TravelCsvExportService::TYPE_DETAIL, TravelCsvExportService::TYPE_SUMMARY], true)) {
            wp_die(esc_html__('指定が正しくありません。', 'ims-portal'), '', ['response' => 400]);
        }

        $result = TravelCsvExportService::collect($year_month);
        if ($result['count'] === 0) {
            wp_die(esc_html__('この月に確定済みの社員がいないため、CSVを作成できません。', 'ims-portal'), '', ['response' => 404]);
        }

        $body = TravelCsvExportService::csv($type, $result[$type]);

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . TravelCsvExportService::filename($type, $year_month) . '"');
        header('Content-Length: ' . strlen($body));
        echo $body; // CSV（HTMLではないためエスケープしない）
        exit;
    }

    /** 月次提出状況のダウンロード欄に出すボタン（人事管理担当者以上のときだけ03が呼ぶ）。 */
    public static function render_buttons(string $year_month): void
    {
        if (!MonthlySummaryService::can_final_approve()) {
            return;
        }
        $count = TravelCsvExportService::collect($year_month, false)['count'];
        if ($count === 0) {
            return;
        }
        $url = static fn(string $type): string => wp_nonce_url(add_query_arg([
            'action'     => 'ims_monthly_travel_csv',
            'year_month' => $year_month,
            'type'       => $type,
        ], admin_url('admin-post.php')), self::NONCE);
        ?>
        <br><br>
        <strong>交通費・車両借り上げのファイル</strong><br>
        確定済みの社員（<?php echo (int) $count; ?>名分）の通勤の交通費と車両借り上げを、Excelで開けるCSVで保存します。<br>
        <a class="button" href="<?php echo esc_url($url(TravelCsvExportService::TYPE_DETAIL)); ?>">日ごとの明細（CSV）</a>
        <a class="button" href="<?php echo esc_url($url(TravelCsvExportService::TYPE_SUMMARY)); ?>">事業別の集計（CSV）</a>
        <a class="button" href="<?php echo esc_url(TravelPrintPage::url($year_month)); ?>" target="_blank" rel="noopener">明細を印刷・PDF保存（確定済みの全員分）</a>
        <?php
    }
}
