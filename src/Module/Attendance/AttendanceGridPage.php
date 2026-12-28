<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Core\Layout;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * スタッフ向け月次勤務表グリッド `/portal/attendance/`（03_attendance_management.md §4.1）。
 *
 * 3eで表示専用として実装し、3e-2で書き込み系（事業別時間割当てモーダル・
 * 勤怠フラグの変更）を追加した。AttendanceFlagService / ProjectHourService への
 * 実際の保存は Module\Attendance\RestController（REST API）が担い、このクラスは
 * 初期HTML描画とJSへ渡すデータの組み立てに徹する（業務判定は一切行わない）。
 *
 * 意図的に簡略化・見送った点（要件定義書との差分）：
 * ・タブ構成（勤怠／交通費／車両借り上げ／集計表）… 04（交通費・車両借上げ）・
 *   3g（月次スナップショット）が未実装のため、勤怠タブの中身のみを単独ページとして
 *   実装した。他タブは該当モジュール実装時に統合する。
 * ・「まとめて提出」ボタン … 3f-4bで勤怠分のみの提出ボタンを追加した。交通費・車両借上げ
 *   モジュール（04）が未実装のため、3点まとめての提出は該当モジュール実装時に対応する。
 * ・右パネルの sticky 事業別集計 … 本実装ではページ上部の集計ブロックとして表示する
 *   （情報は同一だが、スクロール追従はしない簡略版）。
 * ・交通費アイコン行（🚗） … 04モジュール未実装のため省略した。
 * ・有給等のフラグ日のセル内テキスト表示 … 本実装では上部サマリー行のフラグ表示に
 *   統一し、グリッド内は列全体を淡色にするだけに留めた（rowspan によるセル結合は
 *   実装コストに対して3eの主目的（実績の可視化）への寄与が小さいため見送った）。
 * ・祝日の色分け … 祝日カレンダーが未実装のため、土日のみ色分けする。
 * ・グリッドの表示時間帯（§4.1「表示開始・終了時刻はプラグイン設定で変更可能」）…
 *   設定画面は未実装。8:00〜21:45（要件定義書の例と同じ）を定数として固定している。
 *   この範囲外の深夜勤務はグリッドには描画されないが、実労働時間・残業等の集計
 *   （日次サマリー行・月次総括）には正しく反映される。
 * ・保存後の画面更新（3e-2） … 要件定義書は「Fetch APIによる非同期更新」で該当セルのみ
 *   即時に描き替えるとしているが、グリッドの色分けロジック（PHP側）をJSで二重実装する
 *   コストを避けるため、保存自体はFetch APIで行いつつ、成功後は
 *   ページを再読み込みしてサーバー側の描画結果を反映する簡略実装とした。
 * ・事業別時間割当てモーダルの時刻入力は HTML の `<input type="time">` を使うため、
 *   日をまたぐ割当て（26:00 のような表記）は入力できない。バックエンド
 *   （ProjectHourCalculator）は対応済みだが、UIからの日またぎ入力は今後の課題。
 */
final class AttendanceGridPage
{
    private const SLUG = 'attendance';

    /** タブ（3l）。 */
    private const TAB_GRID      = 'grid';
    private const TAB_STATEMENT = 'statement';
    private const TAB_TRAVEL    = 'travel'; // 04（交通費。4e）
    private const TAB_VEHICLE   = 'vehicle'; // 04（車両借り上げ。4h）

    /** グリッドの表示範囲（分・work_date 0時起点）。8:00〜21:45（§4.1の例に合わせた既定値）。 */
    private const GRID_START_MINUTES = 8 * 60;
    private const GRID_END_MINUTES   = 21 * 60 + 45;
    private const SLOT_MINUTES       = 15;

    /** グリッド内で「フラグあり」として列全体を淡色にする対象（フラグなし・休日出勤以外）。 */
    private const FLAGGED_COLUMN_FLAGS = [
        AttendanceFlagCalculator::PAID_LEAVE,
        AttendanceFlagCalculator::HOURLY_LEAVE,
        AttendanceFlagCalculator::HALF_DAY_AM,
        AttendanceFlagCalculator::HALF_DAY_PM,
        AttendanceFlagCalculator::LEGAL_SUBSTITUTE,
        AttendanceFlagCalculator::SCHEDULED_SUBSTITUTE,
    ];

    public static function init(): void
    {
        add_action('ims_portal_register_page', static function (string $router_class): void {
            $router_class::register(self::SLUG, self::class);
        });

        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 20);
    }

    public static function enqueue(): void
    {
        if (!self::is_current_page()) {
            return;
        }
        wp_enqueue_style(
            'ims-attendance-grid',
            IMS_PORTAL_URL . 'assets/css/attendance-grid.css',
            ['ims-portal-layout'],
            IMS_PORTAL_VERSION
        );
        wp_enqueue_style(
            'ims-attendance-statement',
            IMS_PORTAL_URL . 'assets/css/attendance-statement.css',
            ['ims-attendance-grid'],
            IMS_PORTAL_VERSION
        );
        wp_enqueue_style(
            'ims-attendance-remote',
            IMS_PORTAL_URL . 'assets/css/attendance-remote.css',
            ['ims-attendance-grid'],
            IMS_PORTAL_VERSION
        );
        wp_enqueue_script(
            'ims-attendance-grid',
            IMS_PORTAL_URL . 'assets/js/attendance-grid.js',
            ['ims-portal-js'],
            IMS_PORTAL_VERSION,
            true
        );

        // モーダル・フラグ変更（3e-2）がJS側で必要とするデータをまとめて渡す。
        // imsPortal（restUrl・nonce）は core の Assets が既に localize 済み。
        $user_id    = get_current_user_id();
        $year_month = self::resolve_month();
        $data       = AttendanceGridService::month_data($user_id, $year_month);
        $status     = MonthlySummaryService::status_summary($user_id, $year_month);

        $days_for_js = [];
        foreach ($data['days'] as $date => $day) {
            $allocations = array_map(static function (array $a): array {
                return [
                    'businessId' => $a['business_id'],
                    'start'      => self::minutes_to_input_value($a['start_minutes']),
                    'end'        => self::minutes_to_input_value($a['end_minutes']),
                ];
            }, $day['allocations']);

            $days_for_js[$date] = [
                'flag'           => $day['attendance_flag'],
                'clockIn'        => self::minutes_to_label($day['clock_in_minutes']),
                'clockOut'       => self::minutes_to_label($day['clock_out_minutes']),
                'roundedActualLabel' => $day['rounded_actual_minutes'] !== null ? self::format_hours((int) $day['rounded_actual_minutes']) : null,
                'allocations'    => $allocations,
            ];
        }

        $flags = [];
        foreach (AttendanceFlagCalculator::FLAGS as $flag) {
            $flags[$flag] = AttendanceFlagCalculator::label($flag);
        }

        wp_localize_script('ims-attendance-grid', 'imsAttendanceGrid', [
            'routes' => [
                'flag'          => 'attendance/day/{date}/flag',
                'remoteWork'    => 'attendance/day/{date}/remote-work',
                'projectHours'  => 'attendance/day/{date}/project-hours',
                'submit'        => 'attendance/month/{year_month}/submit',
            ],
            'businesses' => $data['businesses'],
            'flags'      => $flags,
            'days'       => $days_for_js,
            'yearMonth'  => $year_month,
            'isEditable' => $status['is_editable'],
            // 5w：有給休暇申請からだけ付けるフラグ（選んだらサーバーに問い合わせ、申請画面へ案内する）
            'applicationFlags' => AttendanceFlagCalculator::APPLICATION_FLAGS,
            // 3q-2：有給日の入力モーダルで目標として出す所定労働時間
            'scheduledLabel' => self::format_hours((int) round(\IMS\Support\UserRepository::get_scheduled_work_hours($user_id) * 60)),
        ]);
    }

    private static function is_current_page(): bool
    {
        return get_query_var('ims_portal_page') === self::SLUG;
    }

    public static function render(): void
    {
        $user_id    = get_current_user_id();
        $year_month = self::resolve_month();

        $data   = AttendanceGridService::month_data($user_id, $year_month);
        $status = MonthlySummaryService::status_summary($user_id, $year_month);

        $tab = self::resolve_tab();

        Layout::render_header(__('勤怠', 'ims-portal'));
        ?>
        <div class="ag-wrap">
            <?php self::render_head($year_month, $data['period']); ?>
            <?php self::render_status_banner($year_month, $status, $status['is_editable'] ? MonthlySummaryService::submission_period_error($user_id, $data) : null); ?>
            <?php self::render_tabs($year_month, $tab); ?>
            <?php if ($tab === self::TAB_STATEMENT) : ?>
                <?php MonthlyStatementView::render($user_id, $year_month); ?>
            <?php elseif ($tab === self::TAB_TRAVEL) : ?>
                <?php \IMS\Module\Travel\TravelTabView::render($user_id, $year_month, $data['period']['start'], $data['period']['end']); ?>
            <?php elseif ($tab === self::TAB_VEHICLE) : ?>
                <?php \IMS\Module\Travel\VehicleTabView::render($user_id, $year_month, $data['period']['start'], $data['period']['end']); ?>
            <?php elseif (isset(self::extra_tabs()[$tab])) : ?>
                <?php do_action('ims_attendance_tab_render', $tab, $user_id, $year_month); // ほかのモジュールのタブ（09 の有給など。5z-8） ?>
            <?php else : ?>
                <?php self::render_legend($data['businesses'], $data['business_totals']); ?>
                <?php self::render_grid($data, $status['is_editable']); ?>
                <?php self::render_modal(); ?>
            <?php endif; ?>
        </div>
        <?php
        Layout::render_footer();
    }

    /**
     * タブ（§4.1「画面統合（タブ構成）」の簡略版。3l）。交通費タブは04モジュール（4e）。車両借り上げは未実装。切り替えは ?tab= のページ遷移で行う（JSで二重に描画しない）。
     */
    private static function render_tabs(string $year_month, string $current): void
    {
        $tabs = [
            self::TAB_GRID      => __('勤怠', 'ims-portal'),
            self::TAB_TRAVEL    => __('交通費', 'ims-portal'),
            self::TAB_VEHICLE   => __('車両借り上げ', 'ims-portal'),
            self::TAB_STATEMENT => __('集計表', 'ims-portal'),
        ] + self::extra_tabs();
        ?>
        <nav class="ag-tabs" aria-label="<?php esc_attr_e('表示の切り替え', 'ims-portal'); ?>">
            <?php foreach ($tabs as $key => $label) : ?>
                <a class="ag-tab<?php echo $key === $current ? ' is-current' : ''; ?>"
                   href="<?php echo esc_url(self::month_url($year_month, $key)); ?>"
                   <?php echo $key === $current ? 'aria-current="page"' : ''; ?>>
                    <?php echo esc_html($label); ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    /** 表示中のタブ（?tab=statement で集計表。それ以外は勤怠）。 */
    private static function resolve_tab(): string
    {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        return in_array($tab, [self::TAB_STATEMENT, self::TAB_TRAVEL, self::TAB_VEHICLE], true) || isset(self::extra_tabs()[$tab]) ? $tab : self::TAB_GRID;
    }

    /**
     * ほかのモジュールが足すタブ（5z-8）。03 はそのモジュールを知らない（09 の「有給」など）。
     * フィルタ `ims_attendance_extra_tabs`：['タブのキー' => '表示名']。中身は `ims_attendance_tab_render`（$tab, $user_id, $year_month）で描く。
     * 組み込みのタブと同じキーは無視する。
     *
     * @return array<string, string>
     */
    private static function extra_tabs(): array
    {
        $out = [];
        foreach ((array) apply_filters('ims_attendance_extra_tabs', []) as $key => $label) {
            $key = sanitize_key((string) $key);
            if ($key !== '' && !in_array($key, [self::TAB_GRID, self::TAB_STATEMENT, self::TAB_TRAVEL, self::TAB_VEHICLE], true)) {
                $out[$key] = (string) $label;
            }
        }
        return $out;
    }

    /**
     * 月次提出のステータスバナー（3f-4b。§4.1「共通ヘッダー（提出ステータス・
     * まとめて提出ボタン）」の簡略版。交通費・車両借り上げモジュール未実装のため
     * 勤怠分のみの「提出」とする）。
     *
     * @param array{status:string, label:string, is_editable:bool, rejection_comment:?string} $status
     * @param string|null $not_yet まだ提出できない理由（A53）。あればボタンを押せなくして理由を出す
     */
    private static function render_status_banner(string $year_month, array $status, ?string $not_yet = null): void
    {
        ?>
        <div class="ag-status-banner ag-status-<?php echo esc_attr($status['status']); ?>">
            <span class="ag-status-label"><?php echo esc_html($status['label']); ?></span>
            <?php if ($status['rejection_comment']) : ?>
                <p class="ag-status-comment">
                    <?php esc_html_e('差し戻し理由：', 'ims-portal'); ?><?php echo esc_html($status['rejection_comment']); ?>
                </p>
            <?php endif; ?>
            <?php if ($status['is_editable']) : ?>
                <button type="button" class="btn btn-primary" id="ag-submit-btn" data-year-month="<?php echo esc_attr($year_month); ?>"<?php disabled($not_yet !== null); ?>>
                    <?php esc_html_e('この月の勤怠を提出する', 'ims-portal'); ?>
                </button>
                <?php if ($not_yet !== null) : ?>
                    <span class="ag-status-note"><?php echo esc_html($not_yet); ?></span>
                <?php endif; ?>
            <?php else : ?>
                <span class="ag-status-note"><?php esc_html_e('提出済みのため、この月の内容は編集できません。', 'ims-portal'); ?></span>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── ヘッダー・月送り ───────────────────────────────────

    /** @param array{start:string, end:string, deadline:string} $period */
    private static function render_head(string $year_month, array $period): void
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        [$prev_ym, $next_ym] = self::adjacent_months($year_month);
        $is_shifted = $period['start'] !== sprintf('%04d-%02d-01', $year, $month);
        ?>
        <div class="ag-head">
            <span class="ag-card-title"><?php esc_html_e('月次勤務表', 'ims-portal'); ?></span>
            <div class="ag-month-nav">
                <a class="ag-month-btn" href="<?php echo esc_url(self::month_url($prev_ym, self::resolve_tab())); ?>" aria-label="<?php esc_attr_e('前の月', 'ims-portal'); ?>">‹</a>
                <span class="ag-month-label"><?php echo esc_html(sprintf('%d年%d月分', $year, $month)); ?></span>
                <a class="ag-month-btn" href="<?php echo esc_url(self::month_url($next_ym, self::resolve_tab())); ?>" aria-label="<?php esc_attr_e('次の月', 'ims-portal'); ?>">›</a>
            </div>
        </div>
        <p class="ag-period">
            <?php echo esc_html(self::format_period_range($period['start'], $period['end'])); ?>
            <?php if ($is_shifted) : ?>
                <span class="ag-period-note"><?php esc_html_e('（給与計算サイクル設定の締め日に基づく対象期間）', 'ims-portal'); ?></span>
            <?php endif; ?>
        </p>
        <p class="ag-note">
            <?php esc_html_e('セルをダブルクリックすると、その日の事業別時間を入力できます。勤怠フラグは下の「勤怠フラグ」行から変更できます。自宅で働いた日は、その下の「在宅」行で選んでください。入力が終わったら、下の「提出する」ボタンから提出してください。', 'ims-portal'); ?>
        </p>
        <?php
    }

    private static function format_period_range(string $start, string $end): string
    {
        $start_ts = strtotime($start);
        $end_ts   = strtotime($end);
        return sprintf(
            '対象期間：%s 〜 %s',
            date('n月j日', $start_ts),
            date('n月j日', $end_ts)
        );
    }

    /**
     * @param array<int, array{id:int, name:string, color:string}> $businesses
     * @param array<int, int> $business_totals
     *
     * 管理者向け確認画面（AdminAttendanceGridPage。3j-1）でもスタッフ画面と同じ見た目で
     * 表示するため public にしている（§4.2「スタッフ画面と完全に統一」）。
     */
    public static function render_legend(array $businesses, array $business_totals): void
    {
        ?>
        <div class="ag-legend">
            <span class="ag-legend-title"><?php esc_html_e('事業別集計（今月）', 'ims-portal'); ?></span>
            <?php if ($businesses === []) : ?>
                <span class="ag-legend-empty"><?php esc_html_e('有効な事業がありません。', 'ims-portal'); ?></span>
            <?php endif; ?>
            <ul class="ag-legend-list">
                <?php foreach ($businesses as $b) : ?>
                    <?php $minutes = $business_totals[$b['id']] ?? 0; ?>
                    <li class="ag-legend-item">
                        <span class="ag-swatch" style="background:<?php echo esc_attr($b['color']); ?>;"></span>
                        <span class="ag-legend-name"><?php echo esc_html($b['name']); ?></span>
                        <span class="ag-legend-hours"><?php echo esc_html(self::format_hours($minutes)); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    // ── グリッド本体 ──────────────────────────────────────

    /**
     * @param array{businesses: array<int, array{id:int, name:string, color:string}>, days: array<string, array<string, mixed>>, business_totals: array<int,int>} $data
     *
     * render_legend() と同じ理由で public（管理者向け確認画面は $is_editable = false で呼ぶ）。
     */
    public static function render_grid(array $data, bool $is_editable): void
    {
        $days = $data['days'];
        $business_by_id = [];
        foreach ($data['businesses'] as $b) {
            $business_by_id[$b['id']] = $b;
        }
        $slots = range(self::GRID_START_MINUTES, self::GRID_END_MINUTES, self::SLOT_MINUTES);
        ?>
        <div class="ag-table-scroll<?php echo $is_editable ? '' : ' ag-table-readonly'; ?>">
            <table class="ag-table">
                <thead>
                    <tr class="ag-row-daynum">
                        <th class="ag-col-time"><?php esc_html_e('時刻', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <th class="<?php echo esc_attr(self::day_header_class($day)); ?>">
                                <?php echo (int) $day['day']; ?>
                                <?php if ($day['attendance_flag'] !== AttendanceFlagCalculator::NONE) : ?>
                                    <span class="ag-flag-badge"><?php echo esc_html($day['flag_label']); ?></span>
                                <?php endif; ?>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="ag-row-summary">
                        <th class="ag-col-time"><?php esc_html_e('勤怠フラグ', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <td class="<?php echo esc_attr(self::day_cell_class($day)); ?>" data-date="<?php echo esc_attr($day['date']); ?>">
                                <?php $flag_lock = $day['flag_lock'] ?? null; // 5w：決裁済みの有給休暇申請の日 ?>
                                <select class="ag-flag-select<?php echo $flag_lock !== null ? ' is-locked' : ''; ?>" data-date="<?php echo esc_attr($day['date']); ?>" data-current="<?php echo esc_attr($day['attendance_flag']); ?>" <?php disabled(!$is_editable || $flag_lock !== null); ?><?php echo $flag_lock !== null ? ' title="' . esc_attr($flag_lock) . '"' : ''; ?>>
                                    <?php foreach (AttendanceFlagCalculator::FLAGS as $flag_value) : ?>
                                        <option value="<?php echo esc_attr($flag_value); ?>" <?php selected($day['attendance_flag'], $flag_value); ?>>
                                            <?php echo esc_html(AttendanceFlagCalculator::label($flag_value)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php self::render_remote_row($days, $is_editable); ?>
                    <tr class="ag-row-summary">
                        <th class="ag-col-time"><?php esc_html_e('出勤', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <td class="<?php echo esc_attr(self::day_cell_class($day)); ?>" data-date="<?php echo esc_attr($day['date']); ?>">
                                <?php echo esc_html(self::minutes_to_label($day['clock_in_minutes'])); ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="ag-row-summary">
                        <th class="ag-col-time"><?php esc_html_e('退勤', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <td class="<?php echo esc_attr(self::day_cell_class($day)); ?>" data-date="<?php echo esc_attr($day['date']); ?>">
                                <?php echo esc_html(self::minutes_to_label($day['clock_out_minutes'])); ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="ag-row-summary">
                        <th class="ag-col-time"><?php esc_html_e('実労働', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <td class="<?php echo esc_attr(self::day_cell_class($day)); ?><?php echo $day['needs_allocation'] ? ' ag-needs-allocation' : ''; ?>"
                                data-date="<?php echo esc_attr($day['date']); ?>">
                                <?php echo $day['actual_minutes'] !== null ? esc_html(self::format_hours((int) $day['actual_minutes'])) : '—'; ?>
                                <?php if ($day['needs_allocation']) : ?>
                                    <span class="ag-needs-badge">⚠️ <?php esc_html_e('要入力', 'ims-portal'); ?></span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($slots as $t) : ?>
                        <tr class="<?php echo esc_attr(self::slot_row_class($t)); ?>">
                            <th class="ag-col-time">
                                <?php echo $t % 60 === 0 ? esc_html(self::minutes_to_label($t)) : ''; ?>
                            </th>
                            <?php foreach ($days as $day) : ?>
                                <?php self::render_slot_cell($day, $t, $business_by_id); ?>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * 在宅の行（§3.6。5ac-1）。編集できるときはプルダウン、読み取り専用（提出後・管理者の確認画面・印刷）では文字で出す。
     * 読み取り専用で在宅の日が1日も無ければ、行ごと出さない。
     *
     * @param array<string, array<string, mixed>> $days
     */
    private static function render_remote_row(array $days, bool $is_editable): void
    {
        $value_of = static fn(array $day): string => (string) ($day['remote_work'] ?? RemoteWorkCalculator::NONE);
        if (!$is_editable && array_filter($days, static fn(array $day): bool => $value_of($day) !== RemoteWorkCalculator::NONE) === []) {
            return;
        }
        ?>
                    <tr class="ag-row-summary ag-row-remote">
                        <th class="ag-col-time"><?php esc_html_e('在宅', 'ims-portal'); ?></th>
                        <?php foreach ($days as $day) : ?>
                            <?php
                            $value   = $value_of($day);
                            $flag    = (string) $day['attendance_flag'];
                            $options = RemoteWorkCalculator::options($flag);
                            ?>
                            <td class="<?php echo esc_attr(self::day_cell_class($day)); ?>">
                                <?php if ($is_editable && $options !== []) : ?>
                                    <select class="ag-remote-select is-<?php echo esc_attr($value); ?>" data-date="<?php echo esc_attr($day['date']); ?>" data-current="<?php echo esc_attr($value); ?>" aria-label="<?php echo esc_attr((int) $day['day'] . '日の在宅'); ?>">
                                        <?php foreach ($options as $option) : ?>
                                            <option value="<?php echo esc_attr($option); ?>" <?php selected($value, $option); ?>><?php echo esc_html(RemoteWorkCalculator::label($option, $flag)); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php elseif ($value !== RemoteWorkCalculator::NONE) : ?>
                                    <span class="ag-remote-text is-<?php echo esc_attr($value); ?>"><?php echo esc_html(RemoteWorkCalculator::label($value, $flag)); ?></span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
        <?php
    }

    /**
     * @param array<string, mixed> $day
     * @param array<int, array{id:int, name:string, color:string, text_color:string}> $business_by_id
     */
    private static function render_slot_cell(array $day, int $t, array $business_by_id): void
    {
        $classes = ['ag-cell'];
        if (in_array($day['attendance_flag'], self::FLAGGED_COLUMN_FLAGS, true)) {
            $classes[] = 'ag-col-flagged';
        }

        $clock_in  = $day['clock_in_minutes'];
        $clock_out = $day['clock_out_minutes'];
        $in_shift  = $clock_in !== null && $clock_out !== null && $t >= $clock_in && $t < $clock_out;

        $style = '';
        $label = '';

        if (!$in_shift) {
            $classes[] = 'ag-cell-outside';
        } elseif (self::in_any_range($t, $day['breaks'])) {
            $classes[] = 'ag-cell-break';
        } else {
            $alloc = self::allocation_at($t, $day['allocations']);
            if ($alloc !== null) {
                $classes[] = 'ag-cell-business';
                $business = $business_by_id[$alloc['business_id']] ?? null;
                if ($business !== null) {
                    $style = 'background:' . esc_attr($business['color']) . ';color:' . esc_attr($business['text_color']) . ';';
                    if (BusinessTextColor::is_darker_than_background($business['color'], $business['text_color'])) {
                        $classes[] = 'ag-cell-dark-text';
                    }
                    if ($t === $alloc['start_minutes']) {
                        $label = $business['name'];
                    }
                }
            } elseif ($day['needs_allocation']) {
                $classes[] = 'ag-cell-needs';
            } else {
                $classes[] = 'ag-cell-worked';
            }
        }
        ?>
        <td class="<?php echo esc_attr(implode(' ', $classes)); ?>"
            data-date="<?php echo esc_attr($day['date']); ?>"
            <?php echo $style !== '' ? 'style="' . $style . '"' : ''; ?>>
            <?php if ($label !== '') : ?>
                <span class="ag-cell-label"><?php echo esc_html($label); ?></span>
            <?php endif; ?>
        </td>
        <?php
    }

    /**
     * 事業別時間割当ての入力モーダル（§3.3）。非表示のまま描画し、JS（3e-2）が
     * ダブルクリック時に対象日のデータ（imsAttendanceGrid.businesses 等）で
     * 中身を組み立てて表示する。事業の選択肢もJS側で生成するため、ここでは骨格のみ。
     */
    private static function render_modal(): void
    {
        ?>
        <div class="ag-modal" id="ag-modal" hidden>
            <div class="ag-modal-backdrop" data-ag-close="1"></div>
            <div class="ag-modal-panel" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('事業別時間の入力', 'ims-portal'); ?>">
                <h2 class="ag-modal-title">
                    <?php esc_html_e('事業別時間の入力', 'ims-portal'); ?>
                    <span id="ag-modal-date"></span>
                </h2>
                <p class="ag-modal-sub" id="ag-modal-target"></p>

                <table class="ag-modal-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('事業', 'ims-portal'); ?></th>
                            <th><?php esc_html_e('開始', 'ims-portal'); ?></th>
                            <th><?php esc_html_e('終了', 'ims-portal'); ?></th>
                            <th><?php esc_html_e('時間', 'ims-portal'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="ag-modal-rows"></tbody>
                </table>
                <button type="button" class="btn btn-secondary" id="ag-modal-add-row">＋ <?php esc_html_e('行を追加', 'ims-portal'); ?></button>

                <p class="ag-modal-error" id="ag-modal-error" hidden></p>

                <div class="ag-modal-actions">
                    <button type="button" class="btn btn-primary" id="ag-modal-save"><?php esc_html_e('保存する', 'ims-portal'); ?></button>
                    <button type="button" class="btn btn-secondary" id="ag-modal-cancel" data-ag-close="1"><?php esc_html_e('キャンセル', 'ims-portal'); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    // ── ヘルパー ────────────────────────────────────────────

    private static function day_header_class(array $day): string
    {
        $classes = ['ag-daynum'];
        if ((int) $day['dow'] === 0) {
            $classes[] = 'is-sun';
        }
        if ((int) $day['dow'] === 6) {
            $classes[] = 'is-sat';
        }
        return implode(' ', $classes);
    }

    private static function day_cell_class(array $day): string
    {
        $classes = ['ag-summary-cell'];
        if ((int) $day['dow'] === 0) {
            $classes[] = 'is-sun';
        }
        if ((int) $day['dow'] === 6) {
            $classes[] = 'is-sat';
        }
        return implode(' ', $classes);
    }

    private static function slot_row_class(int $t): string
    {
        if ($t % 60 === 0) {
            return 'ag-row-hour';
        }
        if ($t % 30 === 0) {
            return 'ag-row-half';
        }
        return 'ag-row-quarter';
    }

    /** @param array<int, array{0:int, 1:int}> $ranges */
    private static function in_any_range(int $t, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($t >= $start && $t < $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, array{business_id:int, start_minutes:int, end_minutes:int}> $allocations
     * @return array{business_id:int, start_minutes:int, end_minutes:int}|null
     */
    private static function allocation_at(int $t, array $allocations): ?array
    {
        foreach ($allocations as $alloc) {
            if ($t >= $alloc['start_minutes'] && $t < $alloc['end_minutes']) {
                return $alloc;
            }
        }
        return null;
    }

    private static function minutes_to_label(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return sprintf('%d:%02d', $h, $m);
    }

    private static function format_hours(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return sprintf('%d時間%02d分', $h, $m);
    }

    /**
     * `<input type="time">` に渡せる 'HH:MM' 形式にする。
     * HTML の time 入力は24時を超える値を扱えないため、1440分以上は 1440 で割った余りに
     * 丸める（日をまたぐ割当ての表示上の簡略化。クラス冒頭コメント参照）。
     */
    private static function minutes_to_input_value(int $minutes): string
    {
        $minutes = $minutes % 1440;
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * 表示対象の年月（'Y-m'）を決める。?ym=YYYY-MM を受け、不正なら締め日の設定から求めた「今日が属する月」
     * （管理画面と同じ。修正管理表 A23。以前はカレンダーの月で、20日・25日締めだと前の期間が出ていた）。
     * この年月は「対象期間の終了日が属する月」のラベル（PayPeriodCalculator参照）。
     */
    private static function resolve_month(): string
    {
        $now_year  = (int) current_time('Y');
        $default   = SalaryCycleSettings::year_month_for_date(current_time('Y-m-d'));

        $ym = isset($_GET['ym']) ? sanitize_text_field(wp_unslash((string) $_GET['ym'])) : '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
            $y  = (int) $m[1];
            $mo = (int) $m[2];
            if ($mo >= 1 && $mo <= 12 && $y >= 2020 && $y <= $now_year + 1) {
                return sprintf('%04d-%02d', $y, $mo);
            }
        }
        return $default;
    }

    /** @return array{0:string, 1:string} */
    private static function adjacent_months(string $year_month): array
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        $prev = mktime(0, 0, 0, $month - 1, 1, $year);
        $next = mktime(0, 0, 0, $month + 1, 1, $year);
        return [date('Y-m', $prev), date('Y-m', $next)];
    }

    /** 月送り・タブ切り替えのURL。勤怠タブ（既定）は tab を付けない。 */
    private static function month_url(string $ym, string $tab = self::TAB_GRID): string
    {
        $args = ['ym' => $ym];
        if ($tab !== self::TAB_GRID) {
            $args['tab'] = $tab;
        }
        return add_query_arg($args, home_url('/portal/' . self::SLUG . '/'));
    }
}
