<?php

declare(strict_types=1);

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

namespace Eccube\Tests\Security;

use Eccube\Security\AuthorityDenyUrlMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthorityDenyUrlMatcherTest extends TestCase
{
    #[DataProvider(methodName: 'matchProvider')]
    public function testMatch(string $prefix, string $denyUrl, string $url, ?bool $expected): void
    {
        $this->assertSame($expected, AuthorityDenyUrlMatcher::match($prefix, $denyUrl, $url));
    }

    /**
     * @return \Iterator<string, array{string, string, string, bool|null}>
     */
    public static function matchProvider(): \Iterator
    {
        yield '前方一致する' => ['/admin', '/content', '/admin/content/page', true];
        yield '大文字小文字を区別しない' => ['/admin', '/Content', '/admin/content', true];
        yield '接頭辞が違えば一致しない' => ['/admin', '/content', '/content', false];
        yield '別の画面には一致しない' => ['/admin', '/content', '/admin/product', false];
        yield '正規表現として扱う' => ['/admin', '/(product|order)/edit', '/admin/order/edit/1', true];
        yield '接頭辞のスラッシュも区切り文字と衝突しない' => ['/sub/admin', '/content', '/sub/admin/content', true];
        yield '閉じ括弧が無いと照合できない' => ['/admin', '/content/(file', '/admin/content/file_manager', null];
        yield '角括弧が閉じていないと照合できない' => ['/admin', '/content/file_manager[', '/admin/content/file_manager', null];
        yield '外側のグループを閉じる拒否URLは照合できない' => ['/admin', '/a)|(b', '/admin/bulk', null];
        yield '拒否URL内のグループを後方参照できる' => ['/admin', '/([a-z])\\2', '/admin/aa', true];
        yield '後方参照に一致しなければ拒否しない' => ['/admin', '/([a-z])\\2', '/admin/product', false];
        yield '存在しないグループへの後方参照は照合できない' => ['/admin', '/([a-z])\\3', '/admin/aa', null];
        yield '接頭辞の括弧は文字どおりに扱う' => ['/sh(op/admin', '/content', '/sh(op/admin/content', true];
        yield '接頭辞のドットは任意の1文字にならない' => ['/shop.v2/admin', '/content', '/shopXv2/admin/content', false];
        yield 'エスケープ済みのスラッシュも照合できる' => ['/admin', '/content\/page', '/admin/content/page/edit', true];
        yield 'エスケープ済みのバックスラッシュの後のスラッシュも照合できる' => ['/admin', '/a\\\\/b', '/admin/a\\/b', true];
        yield 'シャープはそのまま扱う' => ['/admin', '/a#b', '/admin/a#b', true];
    }

    public function testIsValid(): void
    {
        $this->assertTrue(AuthorityDenyUrlMatcher::isValid('/content'));
        $this->assertTrue(AuthorityDenyUrlMatcher::isValid('/(product|order)/edit'));
        $this->assertTrue(AuthorityDenyUrlMatcher::isValid('/content\/page'));
        $this->assertTrue(AuthorityDenyUrlMatcher::isValid('/([a-z])\\2'));
        $this->assertFalse(AuthorityDenyUrlMatcher::isValid('/content/(file'));
        $this->assertFalse(AuthorityDenyUrlMatcher::isValid('/content/file_manager['));
        $this->assertFalse(AuthorityDenyUrlMatcher::isValid('/a)|(b'));
    }
}
