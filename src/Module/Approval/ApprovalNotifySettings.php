<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\Crypto;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議の通知先（Google Chat のチャットルーム URL。05 §2.3）の保存と読み出し。
 *
 * ・共通の通知先（全種類）と、種類ごとの通知先（任意）。種類ごとの通知先があればそちらに送り、無ければ共通に送る。
 * ・URL は「知っていれば誰でもそのルームに投稿できる」認証情報なので、Crypto で暗号化して保存する（CLAUDE.md）。
 *   画面には出さない（「設定済み」とだけ出す）。空欄で保存したら変えない。消すときは「削除する」にチェック。
 * ・判定（どの URL に送るか・URL の形が正しいか）は純粋関数にして、DB/WP に触れずに試せるようにする。
 *
 * 保存先：wp_options 'ims_approval_notify' = ['global' => 暗号文, 'types' => [種類ID => 暗号文]]
 */
final class ApprovalNotifySettings
{
    public const OPTION = 'ims_approval_notify';

    /** @return array{global:string, types:array<int,string>} 暗号文のまま */
    public static function raw(): array
    {
        $opt = get_option(self::OPTION, []);
        $opt = is_array($opt) ? $opt : [];
        $types = [];
        foreach ((array) ($opt['types'] ?? []) as $id => $enc) {
            if ((int) $id > 0 && is_string($enc) && $enc !== '') {
                $types[(int) $id] = $enc;
            }
        }
        return ['global' => is_string($opt['global'] ?? null) ? $opt['global'] : '', 'types' => $types];
    }

    /** その種類の通知先（復号済み）。どちらも無ければ空文字（通知しない）。 */
    public static function webhook_for(int $type_id): string
    {
        $enc = self::pick(self::raw(), $type_id);
        return $enc === '' ? '' : Crypto::decrypt($enc);
    }

    /**
     * 種類ごとの通知先があればそれ、無ければ共通の通知先（暗号文のまま選ぶ。純粋関数）。
     *
     * @param array{global:string, types:array<int,string>} $raw
     */
    public static function pick(array $raw, int $type_id): string
    {
        return $raw['types'][$type_id] ?? $raw['global'];
    }

    /** Google Chat の Webhook URL の形か（https://chat.googleapis.com/ だけを受け付ける。純粋関数）。 */
    public static function is_valid_url(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'chat.googleapis.com'
            && !isset($parts['user'], $parts['pass']);
    }

    /**
     * 画面の入力から保存する内容を決める（純粋関数。暗号化は $encrypt に任せる）。
     * 空欄は「変えない」、削除のチェックは「消す」。形が違う URL があれば何も保存しない。
     *
     * @param array{global:string, types:array<int,string>} $current 暗号文
     * @param array{global?:string, global_clear?:bool, types?:array<int|string,string>, types_clear?:array<int|string,mixed>} $input
     * @param int[] $type_ids 存在する種類
     * @param callable(string):string $encrypt
     * @return array{ok:true, raw:array{global:string, types:array<int,string>}}|array{ok:false, message:string}
     */
    public static function normalize(array $current, array $input, array $type_ids, callable $encrypt): array
    {
        $next = $current;

        if (!empty($input['global_clear'])) {
            $next['global'] = '';
        } else {
            $url = trim((string) ($input['global'] ?? ''));
            if ($url !== '') {
                if (!self::is_valid_url($url)) {
                    return ['ok' => false, 'message' => '共通の通知先の URL の形が正しくありません。https://chat.googleapis.com/ で始まる URL を貼り付けてください。'];
                }
                $next['global'] = $encrypt($url);
            }
        }

        $clear = array_map('intval', array_keys(array_filter((array) ($input['types_clear'] ?? []))));
        foreach ((array) ($input['types'] ?? []) as $id => $url) {
            $id = (int) $id;
            $url = trim((string) $url);
            if (!in_array($id, $type_ids, true) || in_array($id, $clear, true) || $url === '') {
                continue;
            }
            if (!self::is_valid_url($url)) {
                return ['ok' => false, 'message' => '種類ごとの通知先に、形の正しくない URL があります。https://chat.googleapis.com/ で始まる URL を貼り付けてください。'];
            }
            $next['types'][$id] = $encrypt($url);
        }
        foreach ($clear as $id) {
            unset($next['types'][$id]);
        }
        // 無くなった種類の分は持たない
        $next['types'] = array_filter($next['types'], static fn($v, $k): bool => in_array((int) $k, $type_ids, true), ARRAY_FILTER_USE_BOTH);
        ksort($next['types']);
        return ['ok' => true, 'raw' => $next];
    }

    /** @param array{global:string, types:array<int,string>} $raw */
    public static function save(array $raw): void
    {
        update_option(self::OPTION, $raw, false);
    }
}
