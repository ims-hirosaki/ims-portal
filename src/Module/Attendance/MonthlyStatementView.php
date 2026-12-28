<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\User\MasterRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 集計表タブ（月次総括表。03_attendance_management.md §4.1「集計表タブ」。3l）の描画。
 * スタッフ画面（AttendanceGridPage）と管理者向け「勤務表の確認」（AdminAttendanceGridPage）で共通に使う。
 * 値の組み立ては MonthlyStatementCalculator（純粋関数）に任せ、ここは表示だけを行う。
 *
 * 要件定義書の項目のうち、次は前提となるデータ・モジュールが無いため表示しない（画面上に理由を明記）：
 * ・交通費・車両借り上げの事業別内訳と総支給額は、04モジュールがフィルタ `ims_monthly_statement_expenses` で
 *   渡す値を表示する（03は04を知らない。フィルタに応答が無ければ「準備中」と出す。4i）
 * ・欠勤日数 … 稼働日カレンダー未実装（弥生CSVと同じく集計しない。ユーザー確認済み）
 * ・遅刻早退 … 所定の始業・終業時刻のデータが無い
 */
final class MonthlyStatementView
{
    public static function render(int $user_id, string $year_month): void
    {
        $data    = AttendanceGridService::month_data($user_id, $year_month);
        $summary = MonthlySummaryRepository::find($user_id, $year_month);
        $user    = get_userdata($user_id);
        $code    = (string) get_user_meta($user_id, 'employee_code', true);

        $totals = MonthlyStatementCalculator::totals($summary, $data['days']);
        $hourly = MonthlyStatementCalculator::hourly_leave($data['days']);
        $confirmed = MonthlyStatementCalculator::is_confirmed($summary);
        // 在宅の日数と手当（§3.6）。確定済みの月は最終承認で記録した値、それ以外は今の内容と日額から計算した見込み。
        $remote_counts = RemoteWorkCalculator::counts($data['days']);
        $remote        = $confirmed
            ? RemoteAllowanceCalculator::from_json($summary['snapshot_remote_allowance'] ?? null)
            : RemoteAllowanceCalculator::calculate($remote_counts, RemoteAllowanceRepository::rates_for_month($year_month));
        if ($remote !== null) {
            $remote_counts = ['full' => $remote['full_days'], 'half' => $remote['half_days']];
        }
        $has_remote = $remote !== null && $remote['full_days'] + $remote['half_days'] > 0;
        // 最終承認前は、今の給与設定（対象月末日時点）から見込みを出す（4af）。確定済みの月は記録した値だけを使う。
        $estimate = $confirmed ? null : SalarySnapshotRepository::values_for_month($user_id, $year_month);
        $salary   = MonthlyStatementCalculator::salary($summary, MasterRepository::all('allowance', true), $estimate);
        $est_badge = '<span class="ag-st-badge">最終承認前のため見込み</span>';

        // 04（交通費・車両借り上げ）の事業別集計。応答が無ければ null（準備中の表示）。
        $expenses = apply_filters('ims_monthly_statement_expenses', null, $user_id, $year_month);
        $expenses = is_array($expenses) ? $expenses : null;
        $gross    = MonthlyStatementCalculator::gross_total($salary, $expenses, (int) ($remote['amount'] ?? 0));
        ?>
        <div class="ag-statement">
            <section class="ag-st-block">
                <h3 class="ag-st-title">基本情報</h3>
                <table class="ag-st-table">
                    <tr><th>社員番号</th><td><?php echo esc_html($code !== '' ? $code : '—'); ?></td></tr>
                    <tr><th>氏名</th><td><?php echo esc_html($user ? $user->display_name : '—'); ?></td></tr>
                </table>
            </section>

            <section class="ag-st-block">
                <h3 class="ag-st-title">給与・手当<?php echo $salary['is_estimate'] ? $est_badge : ''; ?></h3>
                <?php if (!$salary['recorded'] && $confirmed) : ?>
                    <p class="ag-st-note">最終承認されると、その時点の基本給・手当が記録され、ここに表示されます。</p>
                <?php elseif (!$salary['recorded']) : ?>
                    <p class="ag-st-note">基本給・手当がまだ登録されていないため、表示できません（社員管理の給与・手当設定で登録します）。</p>
                <?php else : ?>
                    <table class="ag-st-table">
                        <tr><th>基本給</th><td class="ag-st-num"><?php echo esc_html($salary['base_salary'] !== null ? MonthlyStatementCalculator::yen($salary['base_salary']) : '—'); ?></td></tr>
                        <?php foreach ($salary['allowances'] as $a) : ?>
                            <tr><th><?php echo esc_html($a['name']); ?></th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen($a['amount'])); ?></td></tr>
                        <?php endforeach; ?>
                        <tr class="ag-st-total"><th>基本給＋手当</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) $salary['subtotal'])); ?></td></tr>
                    </table>
                    <?php if ($salary['is_estimate']) : ?>
                        <p class="ag-st-note">今の給与・手当の設定（この月の月末時点で有効なもの）から計算した見込みです。最終承認の時点の設定で確定します。</p>
                    <?php else : ?>
                        <p class="ag-st-note">金額は最終承認の時点で記録したものです。変更は社員管理の給与・手当設定で行います。</p>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <?php if ($has_remote) : ?>
                <?php self::render_remote_block($remote, $confirmed ? '' : $est_badge); ?>
            <?php endif; ?>

            <section class="ag-st-block">
                <h3 class="ag-st-title">勤務のまとめ<?php echo $totals['is_final'] ? '' : '<span class="ag-st-badge">未提出のため参考値</span>'; ?></h3>
                <table class="ag-st-table">
                    <tr><th>出勤日数</th><td class="ag-st-num"><?php echo esc_html($totals['total_work_days'] . '日'); ?></td></tr>
                    <tr><th>総労働時間</th><td class="ag-st-num"><?php echo esc_html(AttendancePrintCalculator::format_hours($totals['total_actual_minutes'])); ?></td></tr>
                    <tr><th>法定内残業</th><td class="ag-st-num"><?php echo esc_html(AttendancePrintCalculator::format_hours($totals['total_overtime_legal'])); ?></td></tr>
                    <tr><th>法定外残業</th><td class="ag-st-num"><?php echo esc_html(AttendancePrintCalculator::format_hours($totals['total_overtime_illegal'])); ?></td></tr>
                    <tr><th>深夜労働</th><td class="ag-st-num"><?php echo esc_html(AttendancePrintCalculator::format_hours($totals['total_late_night_min'])); ?></td></tr>
                </table>
            </section>

            <section class="ag-st-block">
                <h3 class="ag-st-title">休暇・勤怠のまとめ</h3>
                <table class="ag-st-table">
                    <tr><th>有給</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::days_label($totals['total_paid_leave_days'])); ?></td></tr>
                    <tr><th>時間休</th><td class="ag-st-num"><?php echo esc_html($hourly['days'] . '日（' . AttendancePrintCalculator::format_hours($hourly['minutes']) . '）'); ?></td></tr>
                    <tr><th>欠勤</th><td class="ag-st-num ag-st-muted">集計していません</td></tr>
                    <tr><th>遅刻・早退</th><td class="ag-st-num ag-st-muted">集計していません</td></tr>
                    <tr><th>在宅</th><td class="ag-st-num"><?php echo esc_html(RemoteWorkCalculator::counts_label($remote_counts)); ?></td></tr>
                </table>
                <p class="ag-st-note">在宅は、出勤と退勤の打刻がそろった日を数えます。半日休の残りを自宅で働いた日は「半日在宅」に入ります。<br>欠勤・遅刻早退は、会社の稼働日や始業時刻などの設定がまだ無いため集計していません。</p>
            </section>

            <?php if ($expenses === null) : ?>
                <section class="ag-st-block">
                    <h3 class="ag-st-title">交通費・車両借り上げ</h3>
                    <p class="ag-st-note">交通費・車両借り上げの機能は準備中です。総支給額（基本給＋手当＋交通費＋車両借り上げ）も、準備ができしだい表示します。</p>
                </section>
            <?php else : ?>
                <?php self::render_expense_block('交通費（通勤）', $expenses['commute'] ?? [], $totals['is_final']); ?>
                <?php self::render_expense_block('車両借り上げ', $expenses['vehicle'] ?? [], $totals['is_final']); ?>

                <section class="ag-st-block">
                    <h3 class="ag-st-title">総支給額<?php echo $gross !== null && $salary['is_estimate'] ? $est_badge : ''; ?></h3>
                    <?php if ($gross === null && $confirmed) : ?>
                        <p class="ag-st-note">基本給・手当は最終承認の時点で確定するため、総支給額も最終承認されると表示されます。</p>
                    <?php elseif ($gross === null) : ?>
                        <p class="ag-st-note">基本給・手当がまだ登録されていないため、総支給額は表示できません。</p>
                    <?php else : ?>
                        <table class="ag-st-table">
                            <tr><th>基本給＋手当</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) $salary['subtotal'])); ?></td></tr>
                            <?php if ($has_remote) : ?>
                                <tr><th>在宅ワーク手当</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen($remote['amount'])); ?></td></tr>
                            <?php endif; ?>
                            <tr><th>交通費（通勤）</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) ($expenses['commute']['total'] ?? 0))); ?></td></tr>
                            <tr><th>車両借り上げ</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) ($expenses['vehicle']['total'] ?? 0))); ?></td></tr>
                            <tr class="ag-st-total"><th>総支給額</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen($gross)); ?></td></tr>
                        </table>
                        <?php if ($salary['is_estimate']) : ?>
                            <p class="ag-st-note">見込みの金額です。基本給・手当は最終承認の時点の設定で、交通費・車両借り上げは提出後の内容で確定します。</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * 在宅ワーク手当（日数 × 日額。§3.6）。在宅の日がある月だけ出す。
     *
     * @param array{full_days:int, half_days:int, full_rate:?int, half_rate:?int, amount:int, is_unset:bool} $remote
     * @param string $badge 見込みの印（HTML）。確定済みなら空
     */
    private static function render_remote_block(array $remote, string $badge): void
    {
        ?>
        <section class="ag-st-block">
            <h3 class="ag-st-title">在宅ワーク手当<?php echo $badge; ?></h3>
            <?php if ($remote['is_unset']) : ?>
                <p class="ag-st-note">在宅ワーク手当の日額がまだ設定されていないため、計算できません（人事担当者が「ポータル設定 > 在宅ワーク手当」で登録します）。</p>
            <?php else : ?>
                <table class="ag-st-table">
                    <?php foreach (['完全在宅' => 'full', '半日在宅' => 'half'] as $label => $kind) : ?>
                        <?php if ($remote[$kind . '_days'] > 0) : ?>
                            <tr>
                                <th><?php echo esc_html($label . '（' . $remote[$kind . '_days'] . '日 × ' . MonthlyStatementCalculator::yen((int) $remote[$kind . '_rate']) . '）'); ?></th>
                                <td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen($remote[$kind . '_days'] * (int) $remote[$kind . '_rate'])); ?></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <tr class="ag-st-total"><th>合計</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen($remote['amount'])); ?></td></tr>
                </table>
            <?php endif; ?>
        </section>
        <?php
    }

    /**
     * 交通費・車両借り上げの事業別内訳。
     *
     * 未提出・差し戻し中は、勤務のまとめと同じく「未提出のため参考値」と明記する（提出前は金額が変わりうるため。4ae）。
     *
     * @param array<string, mixed> $block rows（name・color・amount・count）・total・unset_count
     * @param bool $is_final MonthlyStatementCalculator::totals() の is_final（提出済み以降なら true）
     */
    private static function render_expense_block(string $title, array $block, bool $is_final): void
    {
        $rows = $block['rows'] ?? [];
        ?>
        <section class="ag-st-block">
            <h3 class="ag-st-title"><?php echo esc_html($title); ?><?php echo $is_final ? '' : '<span class="ag-st-badge">未提出のため参考値</span>'; ?></h3>
            <?php if ($rows === []) : ?>
                <p class="ag-st-note">この月の記録はありません。</p>
            <?php else : ?>
                <table class="ag-st-table">
                    <?php foreach ($rows as $r) : ?>
                        <tr>
                            <th><?php if ($r['color'] !== null) : ?><span class="ag-swatch" style="background:<?php echo esc_attr($r['color']); ?>;"></span> <?php endif; ?><?php echo esc_html($r['name']); ?>（<?php echo (int) $r['count']; ?>件）</th>
                            <td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) $r['amount'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="ag-st-total"><th>合計</th><td class="ag-st-num"><?php echo esc_html(MonthlyStatementCalculator::yen((int) ($block['total'] ?? 0))); ?></td></tr>
                </table>
                <?php if ((int) ($block['unset_count'] ?? 0) > 0) : ?>
                    <p class="ag-st-note">事業が未設定の記録が<?php echo (int) $block['unset_count']; ?>件あります。提出までに事業を設定してください。</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }
}
