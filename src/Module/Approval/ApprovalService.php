<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Support\Capabilities;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議の業務処理（05 §3・§5.1）。画面・REST はここを呼び、判定は純粋関数（ApprovalFormDefinition・ApprovalStateMachine・
 * ApprovalRouteResolver）に任せる。
 *
 * 5f-1：下書きの保存（新規・更新）と削除。下書き保存は入力の形式だけを見る（必須は提出 5f-2 で見る）。
 * 5f-2：提出。必須まで含めて入力を見て、提出時点の承認者を決めて固定し（'_route_snapshot'）、審査中にする。
 * 5h ：承認者の決裁（承認・差し戻し・却下）。操作できるのは現在のステップの承認者だけ。
 * 5g ：差し戻された申請の再提出（種類は変えられない。承認者は再提出の時点で決め直す）と取り下げ。
 * 5l-2：管理者取消（cancel）。
 * 5j-2：提出前に ims_approval_submit_check で他のデータとの食い違いを見る（有給と勤怠。PaidLeaveGuard）。
 */
final class ApprovalService
{
    public const COMMENT_MAX = 2000;

    /**
     * 入力チェックに渡す情報（今日・選べる事業・紐付けられる出張申請・付けられる領収書）。
     * 領収書は経費精算のときだけ読む（5m-1。ReceiptStore）。$approval_id は本人のものと確かめてから渡す。
     *
     * @return array{today:string, business_ids:int[], trip_ids:int[], receipts:array<string, array{path:string, name:string, mime:string}>, scheduled_minutes:int}
     */
    public static function form_context(int $user_id, string $form_key = '', ?int $approval_id = null): array
    {
        return [
            'today'        => current_time('Y-m-d'),
            'business_ids' => array_map(static fn(array $b): int => (int) $b['business_id'], BusinessRepository::all(false)),
            'trip_ids'     => array_column(ApprovalRepository::linkable_trips($user_id), 'id'),
            'receipts'     => $form_key === ApprovalTypeCatalog::EXPENSE ? ReceiptStore::available($user_id, $approval_id) : [],
            // A22：時間休の上限（所定労働時間より短く）を確かめるため。
            'scheduled_minutes' => (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60),
        ];
    }

    /**
     * 申請画面で選べる種類（有効で、フォームがあるもの。並び順）。
     *
     * @return array<int, array{id:int, type_code:string, type_name:string, form_key:string}>
     */
    public static function selectable_types(): array
    {
        $types = [];
        foreach (RouteRepository::types() as $t) {
            $form = ApprovalFormDefinition::form_key($t['type_code']);
            if ($t['is_active'] && $form !== null) {
                $types[] = ['id' => $t['id'], 'type_code' => $t['type_code'], 'type_name' => $t['type_name'], 'form_key' => $form];
            }
        }
        return $types;
    }

    /**
     * 下書きを保存する。$approval_id が null なら新しく作る。
     *
     * @param array<string, mixed> $input
     * @return array{id:int}|\WP_Error
     */
    public static function save_draft(int $user_id, int $type_id, array $input, ?int $approval_id)
    {
        $type = self::selectable_type($type_id);
        if ($type === null) {
            return new \WP_Error('validation', 'この申請の種類は現在申請できません。');
        }

        if ($approval_id !== null) {
            $row = ApprovalRepository::find_owned($approval_id, $user_id);
            if ($row === null) {
                return new \WP_Error('not_found', '申請が見つかりません。');
            }
            if ((string) $row['status'] !== ApprovalStateMachine::DRAFT) {
                return new \WP_Error('invalid_status', 'この申請はすでに提出されているため、下書きとして保存できません。');
            }
        }

        $result = ApprovalFormDefinition::validate($type['form_key'], $input, false, self::form_context($user_id, $type['form_key'], $approval_id));
        if (!$result['ok']) {
            return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => $result['errors']]);
        }

        if ($approval_id === null) {
            $id = ApprovalRepository::create_draft($user_id, $type_id, $result['meta']);
            if ($id === null) {
                return new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
            }
            self::mark_receipt_attached($user_id, $result['meta']);
            return ['id' => $id];
        }
        $old_receipt = self::unsubmitted_receipt($row);
        if (!ApprovalRepository::update_draft($approval_id, $type_id, $result['meta'])) {
            return new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
        }
        self::mark_receipt_attached($user_id, $result['meta']);
        self::discard_detached_receipt($user_id, $old_receipt, $result['meta']);
        return ['id' => $approval_id];
    }

    /** @return true|\WP_Error */
    public static function delete_draft(int $user_id, int $approval_id)
    {
        $row = ApprovalRepository::find_owned($approval_id, $user_id);
        if ($row === null) {
            return new \WP_Error('not_found', '申請が見つかりません。');
        }
        if ((string) $row['status'] !== ApprovalStateMachine::DRAFT || $row['submitted_at'] !== null) {
            return new \WP_Error('invalid_status', '提出したことのある申請は削除できません（取り下げてください）。');
        }
        $old_receipt = self::unsubmitted_receipt($row);
        if (!ApprovalRepository::delete_draft($approval_id, $user_id)) {
            return new \WP_Error('db_error', '削除に失敗しました。もう一度お試しください。');
        }
        self::discard_detached_receipt($user_id, $old_receipt, []);
        return true;
    }

    /**
     * 提出する。$approval_id が null なら新しく作って提出、あれば本人の下書き・差し戻しの申請を提出する。
     *
     * 差し戻しの再提出（§3.2）：ステップ1からやり直す。種類は変えられない。承認者は再提出した時点で決め直す
     * （提出のたびに「その時点のルート」で固定する。§8.2）。
     * 第1ステップの承認者へのお知らせ（§4.3）は 5i で `ims_approval_submitted` に接続する。
     *
     * @param array<string, mixed> $input
     * @return array{id:int}|\WP_Error
     */
    public static function submit(int $user_id, int $type_id, array $input, ?int $approval_id)
    {
        $type = self::selectable_type($type_id);
        if ($type === null) {
            return new \WP_Error('validation', 'この申請の種類は現在申請できません。');
        }

        $current = ['status' => ApprovalStateMachine::DRAFT, 'current_step' => 1, 'total_steps' => 1, 'applicant_id' => $user_id];
        if ($approval_id !== null) {
            $row = ApprovalRepository::find_owned($approval_id, $user_id);
            if ($row === null) {
                return new \WP_Error('not_found', '申請が見つかりません。');
            }
            if (!ApprovalStateMachine::is_editable((string) $row['status'])) {
                return new \WP_Error('invalid_status', 'この申請はすでに提出されています。');
            }
            if ((string) $row['status'] === ApprovalStateMachine::REJECTED && (int) $row['approval_type_id'] !== $type_id) {
                return new \WP_Error('validation', '再提出では申請の種類を変えられません。');
            }
            $current['status'] = (string) $row['status'];
        }
        $decision = ApprovalStateMachine::decide(ApprovalStateMachine::SUBMIT, $current, $user_id, null, false);
        if (!$decision['ok']) {
            return new \WP_Error($decision['code'] === 'forbidden' ? 'forbidden' : 'invalid_status', $decision['message']);
        }

        $result = ApprovalFormDefinition::validate($type['form_key'], $input, true, self::form_context($user_id, $type['form_key'], $approval_id));
        if (!$result['ok']) {
            return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => $result['errors']]);
        }

        /**
         * 提出前の、他のデータとの食い違いのチェック（5j-2：有給と勤怠。PaidLeaveGuard）。WP_Error を返すと提出しない。
         *
         * @param mixed                 $result   null（他のチェックがエラーを返していればそれ）
         * @param int                   $user_id  申請者
         * @param string                $form_key フォームのキー（ApprovalFormDefinition::form_key）
         * @param array<string, string> $meta     入力チェック済みの入力
         * @param int|null              $approval_id 下書き・差し戻しから出すときの申請ID（新しく出すときは null。5z-9）
         */
        $blocked = apply_filters('ims_approval_submit_check', null, $user_id, $type['form_key'], $result['meta'], $approval_id);
        if (is_wp_error($blocked)) {
            return $blocked;
        }

        $route = self::resolve_route($user_id, $type_id);
        if (!$route['ok']) {
            return new \WP_Error('route', $route['message']);
        }

        $old_receipt = $approval_id !== null ? self::unsubmitted_receipt($row) : null;
        $id = ApprovalRepository::submit(
            $approval_id,
            $user_id,
            $type_id,
            $result['meta'],
            ApprovalRouteResolver::encode_snapshot($route['steps']),
            $route['total_steps']
        );
        if ($id === null) {
            $now = $approval_id !== null ? ApprovalRepository::find_owned($approval_id, $user_id) : null;
            return $now !== null && !ApprovalStateMachine::is_editable((string) $now['status'])
                ? new \WP_Error('invalid_status', 'この申請はすでに提出されています。')
                : new \WP_Error('db_error', '提出に失敗しました。もう一度お試しください。');
        }

        self::mark_receipt_attached($user_id, $result['meta']);
        self::discard_detached_receipt($user_id, $old_receipt, $result['meta']);

        /**
         * 提出された（審査中になった）。
         *
         * @param int $id 申請ID
         * @param int $first_approver_id 第1ステップの承認者
         */
        do_action('ims_approval_submitted', $id, (int) ApprovalRouteResolver::approver_at($route['steps'], 1));
        return ['id' => $id];
    }

    /**
     * 本人が取り下げる（§3.2）。審査中・差し戻しのときだけ。コメントは任意。
     *
     * @return true|\WP_Error
     */
    public static function withdraw(int $user_id, int $approval_id, string $comment)
    {
        $row = ApprovalRepository::find_owned($approval_id, $user_id);
        if ($row === null || (string) $row['status'] === ApprovalStateMachine::DRAFT) {
            return new \WP_Error('not_found', '申請が見つかりません。');
        }
        $decision = ApprovalStateMachine::decide(ApprovalStateMachine::WITHDRAW, [
            'status'       => (string) $row['status'],
            'current_step' => (int) $row['current_step'],
            'total_steps'  => (int) $row['total_steps'],
            'applicant_id' => (int) $row['user_id'],
        ], $user_id, null, false, $comment);
        if (!$decision['ok']) {
            return new \WP_Error($decision['code'] === 'forbidden' ? 'forbidden' : 'invalid_status', $decision['message']);
        }
        $comment = trim($comment);
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            return new \WP_Error('validation', 'コメントは' . self::COMMENT_MAX . '文字以内で入力してください。', ['errors' => ['comment' => 'コメントは' . self::COMMENT_MAX . '文字以内で入力してください。']]);
        }
        $ok = ApprovalRepository::withdraw($approval_id, $user_id, ApprovalStateMachine::is_blank($comment) ? null : $comment);
        if (!$ok) {
            $now = ApprovalRepository::find_owned($approval_id, $user_id);
            return $now !== null && !in_array((string) $now['status'], [ApprovalStateMachine::PENDING, ApprovalStateMachine::REJECTED], true)
                ? new \WP_Error('invalid_status', 'この申請はすでに状態が変わったため、取り下げできません。画面を開き直してください。')
                : new \WP_Error('db_error', '取り下げに失敗しました。もう一度お試しください。');
        }
        return true;
    }

    /**
     * 承認者が決裁する（§3.2・§5.2.2）。$action は approve / reject / dismiss。
     * $expected_step は画面を開いたときのステップ（別の人・別の画面で先に操作されていたら止める）。
     * $expected_submitted_at は画面を開いたときの提出日時。開いたあとに再提出されていたら、新しい内容を見ないまま
     * 決裁しないように止める（A31）。画面からの決裁では必ず渡す。null なら確かめない。
     * 差し戻し・却下はコメント必須。承認は任意。
     *
     * @return array{status:string, current_step:int}|\WP_Error
     */
    public static function decide(int $user_id, int $approval_id, string $action, string $comment, int $expected_step, ?string $expected_submitted_at = null)
    {
        if (!in_array($action, [ApprovalStateMachine::APPROVE, ApprovalStateMachine::REJECT, ApprovalStateMachine::DISMISS], true)) {
            return new \WP_Error('validation', '不正な操作です。');
        }
        $row = ApprovalRepository::find($approval_id);
        $steps = $row !== null ? ApprovalRepository::route_snapshot($approval_id) : null;
        if ($row === null || (string) $row['status'] === ApprovalStateMachine::DRAFT || !ApprovalReviewCalculator::can_view($steps, $user_id)) {
            return new \WP_Error('not_found', '申請が見つかりません。');
        }
        if ($expected_submitted_at !== null && (string) $row['submitted_at'] !== $expected_submitted_at) {
            return new \WP_Error('invalid_status', ApprovalRepository::RESUBMITTED_MESSAGE);
        }
        if ((int) $row['current_step'] !== $expected_step) {
            return new \WP_Error('invalid_status', 'この申請はすでに状態が変わっています。画面を開き直してください。');
        }

        $comment = trim($comment);
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            $msg = 'コメントは' . self::COMMENT_MAX . '文字以内で入力してください。';
            return new \WP_Error('validation', $msg, ['errors' => ['comment' => $msg]]);
        }
        $decision = ApprovalStateMachine::decide($action, [
            'status'       => (string) $row['status'],
            'current_step' => (int) $row['current_step'],
            'total_steps'  => (int) $row['total_steps'],
            'applicant_id' => (int) $row['user_id'],
        ], $user_id, ApprovalRouteResolver::approver_at((array) $steps, (int) $row['current_step']), false, $comment);
        if (!$decision['ok']) {
            if ($decision['code'] === 'comment_required') {
                return new \WP_Error('validation', $decision['message'], ['errors' => ['comment' => $decision['message']]]);
            }
            return new \WP_Error(in_array($decision['code'], ['forbidden', 'self_approval'], true) ? 'forbidden' : 'invalid_status', $decision['message']);
        }

        $result = ApprovalRepository::apply_decision(
            $approval_id,
            $expected_step,
            $decision['status'],
            $decision['current_step'],
            (string) $decision['log_action'],
            $user_id,
            ApprovalStateMachine::is_blank($comment) ? null : $comment,
            $expected_submitted_at
        );
        if (is_wp_error($result)) {
            return $result;
        }

        /**
         * 決裁された（5i で申請者・次の承認者へのお知らせに接続する）。
         *
         * @param int $id 申請ID
         * @param string $log_action step_approved / final_approved / rejected / dismissed
         * @param int $actor_id 決裁した人
         * @param int|null $next_approver_id 次のステップの承認者（途中の承認のときだけ）
         */
        do_action(
            'ims_approval_decided',
            $approval_id,
            (string) $decision['log_action'],
            $user_id,
            $decision['log_action'] === 'step_approved' ? ApprovalRouteResolver::approver_at((array) $steps, $decision['current_step']) : null
        );
        return ['status' => $decision['status'], 'current_step' => $decision['current_step']];
    }

    /**
     * 管理者取消（§3.2・§4.2・§5.3。5l-2）。人事管理担当者以上が、決裁完了の申請だけ取り消せる。理由は必須。
     * 勤怠に反映した内容は、決裁完了のときの記録（'_rollback_snapshot'）で元に戻す（ApprovalRepository::apply_cancel）。
     *
     * @return true|\WP_Error
     */
    public static function cancel(int $actor_id, int $approval_id, string $comment)
    {
        $row = ApprovalRepository::find($approval_id);
        if ($row === null || (string) $row['status'] === ApprovalStateMachine::DRAFT) {
            return new \WP_Error('not_found', '申請が見つかりません。');
        }
        $comment = trim($comment);
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            $msg = '取消の理由は' . self::COMMENT_MAX . '文字以内で入力してください。';
            return new \WP_Error('validation', $msg, ['errors' => ['comment' => $msg]]);
        }
        $decision = ApprovalStateMachine::decide(
            ApprovalStateMachine::CANCEL,
            ['status' => (string) $row['status'], 'current_step' => (int) $row['current_step'], 'total_steps' => (int) $row['total_steps'], 'applicant_id' => (int) $row['user_id']],
            $actor_id,
            null,
            Capabilities::can_manage_masters(),
            $comment
        );
        if (!$decision['ok']) {
            if ($decision['code'] === 'comment_required') {
                return new \WP_Error('validation', '取消の理由を入力してください。', ['errors' => ['comment' => '取消の理由を入力してください。']]);
            }
            return new \WP_Error($decision['code'] === 'forbidden' ? 'forbidden' : 'invalid_status', $decision['message']);
        }

        $result = ApprovalRepository::apply_cancel($approval_id, $actor_id, $comment);
        if (is_wp_error($result)) {
            return $result;
        }
        /**
         * 管理者取消が終わった（5l-3 で申請者への通知に使う）。
         *
         * @param int $id 申請ID
         * @param int $actor_id 取り消した人
         */
        do_action('ims_approval_cancelled', $approval_id, $actor_id);
        return true;
    }

    /** 申請に付けた領収書を「アップロードしただけ」の一覧から外す（5m-1。使い回しを防ぎ、自動で消されないようにする）。 */
    private static function mark_receipt_attached(int $user_id, array $meta): void
    {
        if (isset($meta['receipt_file'])) {
            ReceiptStore::mark_attached($user_id, (string) $meta['receipt_file']);
        }
    }

    /**
     * 一度も提出していない下書きに付いている領収書（A33）。提出したことのある申請は null（前の領収書も記録として残すため、消す対象にしない）。
     *
     * @param array<string, mixed> $row wp_approvals の行（書き換える前）
     * @return array{token:string, path:string, name:string, mime:string}|null
     */
    private static function unsubmitted_receipt(array $row): ?array
    {
        return (string) $row['status'] === ApprovalStateMachine::DRAFT && $row['submitted_at'] === null
            ? ReceiptStore::attached((int) $row['id'])
            : null;
    }

    /** 下書きから外れた領収書のファイルを消す（A33）。保存・削除が終わってから呼ぶ。 */
    private static function discard_detached_receipt(int $user_id, ?array $old_receipt, array $meta): void
    {
        if ($old_receipt !== null && $old_receipt['token'] !== (string) ($meta['receipt_file'] ?? '')) {
            ReceiptStore::discard($user_id, $old_receipt);
        }
    }

    /**
     * いまのルート設定と申請者の承認者設定から、提出したときの承認者の並びを決める（画面のプレビューと共通）。
     *
     * @return array{ok:true, steps:array, total_steps:int}|array{ok:false, code:string, message:string, step:?int}
     */
    public static function resolve_route(int $user_id, int $type_id): array
    {
        return ApprovalRouteResolver::resolve(
            RouteRepository::route_for_type($type_id),
            $user_id,
            UserRepository::get_first_approver_id($user_id),
            UserRepository::get_final_approver_id($user_id),
            [self::class, 'is_available_approver']
        );
    }

    /** 承認者として使えるユーザーか（存在して、在籍している）。 */
    public static function is_available_approver(int $user_id): bool
    {
        return get_userdata($user_id) !== false && !UserRepository::is_retired($user_id);
    }

    /** @return array{id:int, type_code:string, type_name:string, form_key:string}|null */
    private static function selectable_type(int $type_id): ?array
    {
        foreach (self::selectable_types() as $t) {
            if ($t['id'] === $type_id) {
                return $t;
            }
        }
        return null;
    }
}
