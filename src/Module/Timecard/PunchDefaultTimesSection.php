<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

use IMS\Support\Capabilities;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * マイページの「打刻を追加するときの時刻」（02 §3.4・01 §5.2.2。Phase 5aa-1）。
 *
 * 本人が自分の分だけを設定する（保存先はログイン中の本人の usermeta。社員IDは受け取らない）。
 * マイページ（01）には `ims_profile_sections` で寄与し、01 はこのモジュールを知らない。
 */
final class PunchDefaultTimesSection
{
    public const USER_META = 'ims_punch_default_times';
    private const ACTION   = 'ims_save_punch_default_times';
    private const FLASH    = 'ims_punch_default_times_';

    public static function init(): void
    {
        add_action('ims_profile_sections', [self::class, 'render']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_save']);
        add_filter('ims_wp_admin_limited_access', [self::class, 'limited_access']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 20);
    }

    /** @return array<string, array{time:string, next_day:bool}> 追加画面（timecard.js）に渡す初期値 */
    public static function for_user(int $user_id): array
    {
        return PunchDefaultTimes::resolve(PunchDefaultTimes::from_saved(get_user_meta($user_id, self::USER_META, true)));
    }

    /** 一般社員・承認者は wp-admin に入れない（00 §4.3）ため、この保存の処理だけを通す。 */
    public static function limited_access(array $allow): array
    {
        $allow['actions'] = array_merge($allow['actions'] ?? [], [self::ACTION]);
        return $allow;
    }

    public static function enqueue(): void
    {
        if (get_query_var('ims_portal_page') !== 'profile') {
            return;
        }
        wp_enqueue_style(
            'ims-timecard-default-times',
            IMS_PORTAL_URL . 'assets/css/timecard-default-times.css',
            ['ims-portal-layout'],
            IMS_PORTAL_VERSION
        );
    }

    /** 打刻の「追加」を使える人か。同じ日どうしで聞くので「当日のみ」の設定でも真になる。 */
    private static function can_use(int $user_id): bool
    {
        return !UserRepository::is_retired($user_id) && PunchService::can_correct_punch(
            Capabilities::can_manage_users(),
            Capabilities::can_correct_own_punch(),
            Settings::staff_correction_level(),
            '',
            ''
        );
    }

    public static function render(int $user_id): void
    {
        if (!self::can_use($user_id)) {
            return;
        }

        $times  = PunchDefaultTimes::from_saved(get_user_meta($user_id, self::USER_META, true));
        $errors = [];
        $saved  = false;

        // 保存した直後の1回だけ、結果（エラーなら入力した値も）を出す
        $flash = get_transient(self::FLASH . $user_id);
        if (is_array($flash)) {
            delete_transient(self::FLASH . $user_id);
            $errors = (array) ($flash['errors'] ?? []);
            $saved  = $errors === [];
            if (!$saved) {
                $times = PunchDefaultTimes::normalize($flash['input'] ?? []);
            }
        }
        ?>
        <div class="card ims-pdt" id="punch-default-times">
            <div class="card-header"><h2><?php esc_html_e('打刻を追加するときの時刻', 'ims-portal'); ?></h2></div>
            <div class="card-body">
                <p class="ims-pdt-lead"><?php esc_html_e('打刻画面の「追加」を開いたときに、最初から入れておく時刻です。ご自分の勤務に合わせて変更できます。空欄にすると 0:00 になります。設定しても、打刻が自動で入ることはありません。', 'ims-portal'); ?></p>
                <?php if ($saved) : ?>
                    <p class="ims-pdt-message is-saved" role="status"><?php esc_html_e('保存しました。', 'ims-portal'); ?></p>
                <?php endif; ?>
                <?php foreach ($errors as $error) : ?>
                    <p class="ims-pdt-message is-error" role="alert"><?php echo esc_html((string) $error); ?></p>
                <?php endforeach; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <?php wp_nonce_field(self::ACTION); ?>
                    <div class="ims-pdt-grid">
                        <?php foreach (PunchDefaultTimes::LABELS as $type => $label) : ?>
                            <label class="ims-pdt-field">
                                <span><?php echo esc_html($label); ?></span>
                                <input type="time" name="times[<?php echo esc_attr($type); ?>]" value="<?php echo esc_attr($times[$type]); ?>">
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="ims-pdt-note"><?php esc_html_e('夜勤などで出勤より早い時刻を入れると、翌日の時刻として扱います。', 'ims-portal'); ?></p>
                    <button type="submit" class="btn btn-primary"><?php esc_html_e('保存する', 'ims-portal'); ?></button>
                </form>
            </div>
        </div>
        <?php
    }

    public static function handle_save(): void
    {
        check_admin_referer(self::ACTION);
        $user_id = get_current_user_id();
        if (!Capabilities::can_use_portal() || !self::can_use($user_id)) {
            wp_die(esc_html__('この設定を変更する権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }

        $input = isset($_POST['times']) && is_array($_POST['times'])
            ? map_deep(wp_unslash($_POST['times']), 'sanitize_text_field')
            : [];
        $errors = PunchDefaultTimes::errors($input, PunchDatetimeRange::limit_hour(Settings::date_boundary_hour()));
        if ($errors === []) {
            update_user_meta($user_id, self::USER_META, PunchDefaultTimes::normalize($input));
        }
        set_transient(self::FLASH . $user_id, ['errors' => $errors, 'input' => $input], MINUTE_IN_SECONDS);

        wp_safe_redirect(home_url('/portal/profile/#punch-default-times'));
        exit;
    }
}
