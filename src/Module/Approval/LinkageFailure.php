<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 決裁の連動（勤怠・経費への反映）と、管理者取消の巻き戻しに失敗したときの記録（修正管理表 A21）。
 *
 * 以前は全体を元に戻したうえで、操作した承認者の画面に「管理者に連絡してください」と出すだけで、
 * 管理者への通知も記録も残らなかった。承認者が伝えなければ誰も気づかず、原因も後から追えなかった
 * （05 §4.1「エラーを通知する」・§4.2「エラーを管理者に通知」）。そこで失敗したら
 *  ・申請の内部データ（wp_approval_meta の '_linkage_failure'。消さずに追記）と error_log に記録し、
 *  ・稟議の通知先のチャットルームに1回だけ知らせる（ApprovalNotifier::on_linkage_failed）。
 *
 * 記録の形と error_log の1行を作る純粋関数（DB/WPに触れない）。
 */
final class LinkageFailure
{
    public const META_KEY = '_linkage_failure';

    /** 最終承認（決裁完了）の連動 */
    public const CONFIRM = 'confirm';

    /** 管理者取消の巻き戻し */
    public const CANCEL = 'cancel';

    /** 記録・通知に載せるエラー内容の上限（文字） */
    public const MESSAGE_MAX = 300;

    /**
     * @return array{at:string, operation:string, actor_id:int, code:string, message:string}
     */
    public static function record(string $operation, int $actor_id, string $code, string $message, string $at): array
    {
        $message = trim(str_replace(["\r\n", "\r", "\n"], ' ', $message));
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            $message = mb_substr($message, 0, self::MESSAGE_MAX) . '…';
        }
        return [
            'at'        => $at,
            'operation' => $operation === self::CANCEL ? self::CANCEL : self::CONFIRM,
            'actor_id'  => $actor_id,
            'code'      => $code !== '' ? $code : 'linkage_failed',
            'message'   => $message !== '' ? $message : '理由は返されませんでした。',
        ];
    }

    /** error_log に書く1行。 */
    public static function log_line(int $approval_id, array $record): string
    {
        return sprintf(
            '[IMS Portal] 稟議 #%d の%sに失敗し、全体を元に戻しました。操作した人のID: %d / コード: %s / 内容: %s',
            $approval_id,
            self::operation_label((string) $record['operation']),
            (int) $record['actor_id'],
            (string) $record['code'],
            (string) $record['message']
        );
    }

    public static function operation_label(string $operation): string
    {
        return $operation === self::CANCEL ? '管理者取消の巻き戻し' : '決裁完了の連動（勤怠・経費への反映）';
    }
}
