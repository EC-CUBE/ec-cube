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

namespace Eccube\Tests\Util;

use Eccube\Util\FilesystemUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilesystemUtilTest extends TestCase
{
    public function testSizeToHumanReadable()
    {
        $asserts = [
            '435180018' => '415 MB',
            '55548818' => '53 MB',
            '778377' => '760 KB',
            '100' => '100 B',
            '88905297099' => '83 GB',
        ];

        foreach ($asserts as $assert => $expected) {
            $this->assertEquals($expected, FilesystemUtil::sizeToHumanReadable($assert));
        }
    }

    /**
     * パスの途中に同じ名前が現れても、先頭の $prefix だけを置き換える（`/src` や `/app` のようなプロジェクトディレクトリ）.
     */
    #[DataProvider(methodName: 'provide_replace_path_prefix_patterns')]
    public function testReplacePathPrefix(string $path, string $prefix, string $replacement, string $expected)
    {
        $this->assertSame($expected, FilesystemUtil::replacePathPrefix($path, $prefix, $replacement));
    }

    public static function provide_replace_path_prefix_patterns(): iterable
    {
        yield 'ディレクトリ名がパスの途中にも現れる (/src)' => ['/src/src/Eccube/Entity/Product.php', '/src', '', '/src/Eccube/Entity/Product.php'];
        yield 'ディレクトリ名がパスの途中にも現れる (/app)' => ['/app/app/Customize/Entity/Foo.php', '/app', '', '/app/Customize/Entity/Foo.php'];
        yield '通常のディレクトリ' => ['/var/www/html/src/Eccube/Entity/Product.php', '/var/www/html', '', '/src/Eccube/Entity/Product.php'];
        yield '置換後の文字列を付ける (プロキシの置き場)' => ['/src/src/Eccube/Entity/Product.php', '/src', '/src/app/proxy/entity', '/src/app/proxy/entity/src/Eccube/Entity/Product.php'];
        yield 'プレフィックスの外のパスはそのまま' => ['/other/src/Eccube/Entity/Product.php', '/var/www/html', '/x', '/other/src/Eccube/Entity/Product.php'];
    }
}
