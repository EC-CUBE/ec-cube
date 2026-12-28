<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Eccube\Security;

/**
 * 権限設定の拒否URL(AuthorityRole::deny_url)を、URL と照合する。
 *
 * 拒否URLは正規表現として扱い、`{接頭辞}{拒否URL}` で始まる URL に一致させる(大文字小文字は区別しない)。
 * AuthorityVoter のアクセス制御、管理画面のメニューの表示、権限設定の入力チェックが同じ規則で判定するよう、
 * 正規表現の組み立てはここに集める。
 */
final class AuthorityDenyUrlMatcher
{
    /**
     * @param string $prefix 拒否URLの前に付ける文字列(例: `/admin`)。正規表現ではなく文字どおりに一致させる(preg_quote する)
     * @param string $denyUrl 拒否URL
     * @param string $url 照合する URL
     *
     * @return bool|null 一致すれば true、一致しなければ false。正規表現として照合できない場合(不正な正規表現、バックトラック上限など)は null
     */
    public static function match(string $prefix, string $denyUrl, string $url): ?bool
    {
        // preg_match の失敗は例外ではなく警告になるため、@ で抑えて戻り値 false を拾う。
        // 警告を例外に変える debug 時に 500 にしないためでもある。
        // 区切り文字の / をエスケープする。`\/` のように既にエスケープされた文字はそのまま残す
        // (一律に置き換えると `\\/` になり、/ でパターンが閉じてしまうため)。
        $pattern = preg_replace_callback('/\\\\.|\//s', static fn (array $m): string => '/' === $m[0] ? '\/' : $m[0], $denyUrl);

        // 拒否URL単独で正規表現として成り立たない値は照合できないものとする。
        // `/a)|(b` のように外側のグループを閉じる値は、連結すると成り立ってしまい、接頭辞と ^ の制約を外れて一致するため。
        // 先頭の空のグループは、下の照合とグループの番号を揃えるためのもの(拒否URL内の最初のグループは \2 で参照する)。
        if (false === @preg_match('/()'.$pattern.'/', '')) {
            return null;
        }

        $matched = @preg_match('/^('.preg_quote($prefix, '/').$pattern.')/i', $url);

        return false === $matched ? null : 1 === $matched;
    }

    /**
     * 拒否URLが正規表現として照合できる値か。
     */
    public static function isValid(string $denyUrl): bool
    {
        return null !== self::match('', $denyUrl, '');
    }
}
