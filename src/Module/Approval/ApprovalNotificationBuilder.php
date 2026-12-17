<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google Chat に送る稟議の通知の本文（05 §4.3）。純粋関数（DB/WPに触れない）。
 *
 * Chat の Webhook はルームへの投稿で、個人宛てには送れない。そのため本文の1行目に「○○ さんへ」と宛先を書く。
 * ルームの全員が読むので、本文には申請の理由などの自由記述は載せない（種類・対象日などの要約と URL だけ）。
 * 差し戻し・却下のコメントは、§4.3 のとおり載せる（長いものは切り詰める）。
 *
 * 管理者取消（5l-3）は申請者へ、取消の理由つきで送る。残業乖離アラート（5n）はそのスライスで足す。
 */
final class ApprovalNotificationBuilder
{
    public const SUBMITTED      = 'submitted';
    public const STEP_APPROVED  = 'step_approved';
    public const FINAL_APPROVED = 'final_approved';
    public const REJECTED       = 'rejected';
    public const DISMISSED      = 'dismissed';
    public const CANCELLED      = 'cancelled';

    private const COMMENT_MAX = 500;

    /**
     * @param array{
     *   recipient:string, applicant:string, type_name:string, summary:string, url:string,
     *   actor?:string, comment?:?string, step?:int, total?:int, resubmit?:bool, restored?:bool
     * } $d
     */
    public static function build(string $event, array $d): string
    {
        $what  = $d['type_name'] . ($d['summary'] !== '' ? "（{$d['summary']}）" : '');
        $actor = (string) ($d['actor'] ?? '');
        $step  = isset($d['step'], $d['total']) ? "ステップ {$d['step']}/{$d['total']}" : '';

        switch ($event) {
            case self::SUBMITTED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：承認のお願い",
                    "{$d['applicant']} さんから{$d['type_name']}が" . (!empty($d['resubmit']) ? '再提出' : '提出') . 'されました。',
                    $d['summary'] !== '' ? "内容：{$d['summary']}" : '',
                    $step,
                    "確認・決裁はこちら：{$d['url']}",
                ];
                break;
            case self::STEP_APPROVED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：承認のお願い",
                    "{$d['applicant']} さんの{$d['type_name']}を {$actor} さんが承認しました。次はあなたの確認です。",
                    $d['summary'] !== '' ? "内容：{$d['summary']}" : '',
                    $step,
                    "確認・決裁はこちら：{$d['url']}",
                ];
                break;
            case self::FINAL_APPROVED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：決裁完了",
                    "{$what}が決裁完了になりました（最終承認：{$actor} さん）。",
                    "詳しくはこちら：{$d['url']}",
                ];
                break;
            case self::REJECTED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：差し戻し",
                    "{$what}が {$actor} さんから差し戻されました。",
                    self::comment($d['comment'] ?? null),
                    "直して再提出するときはこちら：{$d['url']}",
                ];
                break;
            case self::DISMISSED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：却下",
                    "{$what}が {$actor} さんにより却下されました。この申請は再提出できません。",
                    self::comment($d['comment'] ?? null),
                    "詳しくはこちら：{$d['url']}",
                ];
                break;
            case self::CANCELLED:
                $lines = [
                    "【稟議】{$d['recipient']} さんへ：管理者取消",
                    "決裁完了になっていた{$what}を {$actor} さんが取り消しました。",
                    !empty($d['restored']) ? '決裁完了のときに勤怠や経費に反映した内容は、元に戻しています。' : '',
                    self::comment($d['comment'] ?? null, '取消の理由'),
                    "詳しくはこちら：{$d['url']}",
                ];
                break;
            default:
                return '';
        }
        return implode("\n", array_filter($lines, static fn(string $l): bool => $l !== ''));
    }

    private static function comment(?string $comment, string $label = 'コメント'): string
    {
        $comment = trim((string) $comment);
        if ($comment === '') {
            return '';
        }
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            $comment = mb_substr($comment, 0, self::COMMENT_MAX) . '…（続きは画面で確認してください）';
        }
        return "{$label}：{$comment}";
    }
}
