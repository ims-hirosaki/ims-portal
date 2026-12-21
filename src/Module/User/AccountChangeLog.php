<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ログイン情報（メールアドレス・認証方式）の変更履歴の判定（修正管理表 A1）。
 *
 * メールアドレスはパスワード再設定の送り先、認証方式はログインの方法を決めるため、
 * 書き換えられるとアカウントの乗っ取り・締め出しにつながる。変更前と変更後を
 * 社員ごとに追記し、後から「いつ・誰が・何を変えたか」を追えるようにする。
 * 監査用のため、履歴は追記のみで消さない。
 *
 * WordPress に触れない純粋関数。保存は AccountChangeLogRepository。
 */
final class AccountChangeLog
{
    public const FIELD_EMAIL     = 'email';
    public const FIELD_AUTH_TYPE = 'auth_type';

    private const FIELD_LABELS = [
        self::FIELD_EMAIL     => 'メールアドレス',
        self::FIELD_AUTH_TYPE => 'ログイン方法',
    ];

    private const AUTH_TYPE_LABELS = [
        'google_sso' => 'Googleアカウント',
        'password'   => 'ID・パスワード',
    ];

    /**
     * 変更前と変更後を比べ、変わった項目を返す。メールアドレスは大文字・小文字を区別しない。
     *
     * @param array{email:string,auth_type:string} $before
     * @param array{email:string,auth_type:string} $after
     * @return array<int,array{field:string,before:string,after:string}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ([self::FIELD_EMAIL, self::FIELD_AUTH_TYPE] as $field) {
            $b = trim((string) ($before[$field] ?? ''));
            $a = trim((string) ($after[$field] ?? ''));
            $same = $field === self::FIELD_EMAIL ? strtolower($b) === strtolower($a) : $b === $a;
            if (!$same) {
                $changes[] = ['field' => $field, 'before' => $b, 'after' => $a];
            }
        }
        return $changes;
    }

    /**
     * 履歴に追記した新しい履歴を返す（古い行は変えない）。変更が無ければそのまま返す。
     *
     * @param array<int,array<string,mixed>> $log 今までの履歴（古い順）
     * @param array<int,array{field:string,before:string,after:string}> $changes diff() の結果
     * @param string $at     変更日時（サイトの時刻 Y-m-d H:i:s）
     * @param int    $by     操作した人の user_id
     * @param string $source どこから変えたか（例：'CSV取り込み'）
     * @return array<int,array<string,mixed>>
     */
    public static function append(array $log, array $changes, string $at, int $by, string $source): array
    {
        $log = array_values(array_filter($log, 'is_array'));
        foreach ($changes as $c) {
            $log[] = [
                'at'     => $at,
                'by'     => $by,
                'source' => $source,
                'field'  => (string) $c['field'],
                'before' => (string) $c['before'],
                'after'  => (string) $c['after'],
            ];
        }
        return $log;
    }

    /**
     * 履歴の1行を画面用の文にする。例：「メールアドレス：a@example.com → b@example.com」
     *
     * @param array<string,mixed> $entry
     */
    public static function describe(array $entry): string
    {
        $field = (string) ($entry['field'] ?? '');
        $label = self::FIELD_LABELS[$field] ?? $field;
        return sprintf(
            '%s：%s → %s',
            $label,
            self::value_label($field, (string) ($entry['before'] ?? '')),
            self::value_label($field, (string) ($entry['after'] ?? ''))
        );
    }

    private static function value_label(string $field, string $value): string
    {
        if ($value === '') {
            return '（なし）';
        }
        if ($field === self::FIELD_AUTH_TYPE) {
            return self::AUTH_TYPE_LABELS[$value] ?? $value;
        }
        return $value;
    }
}
