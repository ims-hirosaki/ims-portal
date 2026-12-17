<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請種別の管理（05 §2.1・§5.5「申請種別の管理」）の入力チェックと整形。純粋関数（DB/WPに触れない）。
 *
 * ・一覧の保存：送られた順を並び順（1から）にし、名前・有効/無効を整える。登録済みの種別がすべて、
 *   1回ずつ送られていること（画面を開いている間に他の人が追加した、などで食い違えば保存しない）。
 * ・名前は必須・100文字まで（wp_approval_types.type_name は varchar(100)）・同じ名前は2つ置けない（社員が選び間違えるため）。
 * ・有効な種別が1つも無い状態でも保存できる（社員は申請できなくなる。画面で注意を出す）。
 */
final class TypeEditCalculator
{
    public const NAME_MAX = 100;

    /**
     * @param mixed $order    $_POST の order[]（種別IDを並び順に）
     * @param mixed $names    $_POST の type_name[ID]
     * @param mixed $active   $_POST の is_active[ID]（チェックされたものだけ届く）
     * @param int[] $existing_ids 登録済みの種別ID
     * @return array{ok:true, rows:array<int, array{id:int, type_name:string, is_active:int, sort_order:int}>}
     *       | array{ok:false, message:string}
     */
    public static function normalize_list($order, $names, $active, array $existing_ids): array
    {
        if (!is_array($order) || !is_array($names) || ($active !== null && !is_array($active))) {
            return self::error('入力の形式が正しくありません。');
        }
        $active = is_array($active) ? $active : [];

        $ids = [];
        foreach ($order as $raw) {
            if (!is_scalar($raw) || !ctype_digit((string) $raw)) {
                return self::error('入力の形式が正しくありません。');
            }
            $ids[] = (int) $raw;
        }
        $expected = array_map('intval', $existing_ids);
        $sorted_ids = $ids;
        sort($sorted_ids);
        sort($expected);
        if ($sorted_ids !== $expected) {
            return self::error('申請の種類が、画面を開いた後に変わっています。画面を開き直してから、もう一度保存してください。');
        }

        $rows = [];
        $seen = [];
        foreach ($ids as $i => $id) {
            $name = self::clean_name($names[$id] ?? null);
            $check = self::check_name($name);
            if ($check !== null) {
                return self::error(($i + 1) . " 番目の種類：{$check}");
            }
            if (isset($seen[$name])) {
                return self::error("「{$name}」という名前が2つあります。別の名前にしてください。");
            }
            $seen[$name] = true;
            $rows[] = ['id' => $id, 'type_name' => $name, 'is_active' => !empty($active[$id]) ? 1 : 0, 'sort_order' => $i + 1];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * 追加する種別の名前のチェック。
     *
     * @param mixed $name
     * @param string[] $existing_names
     * @return array{ok:true, type_name:string}|array{ok:false, message:string}
     */
    public static function normalize_new($name, array $existing_names): array
    {
        $name = self::clean_name($name);
        $check = self::check_name($name);
        if ($check !== null) {
            return self::error($check);
        }
        if (in_array($name, array_map('strval', $existing_names), true)) {
            return self::error("「{$name}」はすでにあります。別の名前にしてください。");
        }
        return ['ok' => true, 'type_name' => $name];
    }

    /** 前後の空白（全角を含む）を除き、改行・制御文字を取り除く。 */
    private static function clean_name($name): string
    {
        if (!is_scalar($name)) {
            return '';
        }
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $name) ?? '';
        return preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $name) ?? '';
    }

    private static function check_name(string $name): ?string
    {
        if ($name === '') {
            return '名前を入力してください。';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return '名前は ' . self::NAME_MAX . ' 文字までです。';
        }
        return null;
    }

    /** @return array{ok:false, message:string} */
    private static function error(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
