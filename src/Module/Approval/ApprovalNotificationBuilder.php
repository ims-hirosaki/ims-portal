<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\Google\ChatText;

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
 * 利用者が入力した文字（名前・要約・コメントなど）は、全員の呼び出しなど Chat の特別な書き方にならないよう ChatText を通す（A34）。
 *
 * 管理者取消（5l-3）は申請者へ、取消の理由つきで送る。
 * 残業時間のずれ（5n-2）は divergence()。申請者と承認者全員の名前を1行目に並べて、1回だけ送る
 * （§3.3 は「それぞれに通知」だが、同じルームに同じ文を人数分送ることになるため）。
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
        $d     = self::escape_lines($d, ['recipient', 'applicant', 'type_name', 'summary', 'actor']);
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

    /**
     * 残業時間のずれのアラート（05 §3.3／02 §3.3 の文面）。
     *
     * @param array{recipients:string[], applicant:string, date:string, planned:string, clock_out:string, diff:string} $d
     *        date は 'Y-m-d'、planned・clock_out は表示用の時刻、diff は「＋1時間32分」
     */
    public static function divergence(array $d): string
    {
        $d    = self::escape_lines($d, ['applicant']);
        $d['recipients'] = array_map([ChatText::class, 'line'], $d['recipients']);
        $date = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d['date'], $m) === 1 ? "{$m[1]}年" . (int) $m[2] . '月' . (int) $m[3] . '日' : $d['date'];
        $to   = array_values(array_unique(array_filter($d['recipients'], static fn(string $n): bool => $n !== '')));
        return implode("\n", array_filter([
            '【残業時間のずれを検知しました】',
            $to !== [] ? implode('、', array_map(static fn(string $n): string => "{$n} さん", $to)) . 'へ' : '',
            "申請者 : {$d['applicant']}",
            "対象日 : {$date}",
            "申請の予定終了 : {$d['planned']}",
            "実際の退勤打刻 : {$d['clock_out']}（{$d['diff']}）",
            '勤怠集計は実際の打刻時刻を正として反映します。',
        ], static fn(string $l): bool => $l !== ''));
    }

    /**
     * 決裁の連動・取消の巻き戻しに失敗したことを、人事・管理者に知らせる文（修正管理表 A21）。
     * ルームの全員が読むので、申請の理由などの自由記述は載せない（申請番号・種類・申請者・エラー内容だけ）。
     *
     * @param array{approval_id:int, applicant:string, type_name:string, operation:string, actor:string, error:string, at:string, url:string} $d
     */
    public static function linkage_failed(array $d): string
    {
        $d      = self::escape_lines($d, ['applicant', 'type_name', 'actor', 'error']);
        $cancel = $d['operation'] === LinkageFailure::CANCEL;
        return implode("\n", [
            '【稟議】人事管理担当者・システム管理者の方へ：' . ($cancel ? '取消の巻き戻しに失敗しました' : '決裁の連動に失敗しました'),
            "申請：#{$d['approval_id']} {$d['type_name']}（{$d['applicant']} さん）",
            '操作：' . $d['actor'] . ' さんの' . ($cancel ? '管理者取消' : '最終承認'),
            $cancel
                ? '結果：取消はしていません。申請は決裁完了のまま、勤怠・経費も元のままです。'
                : '結果：承認は取り消しました。申請は審査中のまま、勤怠・経費は変わっていません。',
            "エラー：{$d['error']}",
            "日時：{$d['at']}",
            '原因を確かめてから、もう一度操作してください。',
            "申請の確認はこちら：{$d['url']}",
        ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param string[] $keys 1行で出す、利用者が入力した項目
     */
    private static function escape_lines(array $d, array $keys): array
    {
        foreach ($keys as $k) {
            if (isset($d[$k])) {
                $d[$k] = ChatText::line((string) $d[$k]);
            }
        }
        return $d;
    }

    private static function comment(?string $comment, string $label = 'コメント'): string
    {
        $comment = trim(ChatText::escape((string) $comment));
        if ($comment === '') {
            return '';
        }
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            $comment = mb_substr($comment, 0, self::COMMENT_MAX) . '…（続きは画面で確認してください）';
        }
        return "{$label}：{$comment}";
    }
}
