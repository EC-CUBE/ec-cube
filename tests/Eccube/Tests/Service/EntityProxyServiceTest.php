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

namespace Eccube\Tests\Service;

use Eccube\Attribute\EntityExtension;
use Eccube\Entity\Product;
use Eccube\Service\EntityProxyService;
use Eccube\Tests\EccubeTestCase;
use PhpCsFixer\Tokenizer\CT;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

final class EntityProxyServiceTest extends EccubeTestCase
{
    private ?string $tempOutputDir = null;

    protected ?EntityProxyService $entityProxyService = null;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->entityProxyService = static::getContainer()->get(EntityProxyService::class);
        $this->tempOutputDir = tempnam(sys_get_temp_dir(), 'ProxyGeneratorTest');
        unlink($this->tempOutputDir);
        mkdir($this->tempOutputDir);
    }

    /**
     * {@inheritdoc}
     */
    protected function tearDown(): void
    {
        $files = Finder::create()
            ->in($this->tempOutputDir)
            ->files();
        $f = new Filesystem();
        $f->remove($files);
        parent::tearDown();
    }

    public function testGenerate()
    {
        $this->entityProxyService->generate([__DIR__], [], $this->tempOutputDir);

        $generatedFile = $this->tempOutputDir.'/src/Eccube/Entity/Product.php';
        $this->assertFileExists($generatedFile);

        // Traitのuse句があるかどうか
        $tokens = Tokens::fromCode(file_get_contents($generatedFile));
        $sequence = $tokens->findSequence([
            [CT::T_USE_TRAIT],
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_ProductTrait'],
        ]);
        $this->assertNotNull($sequence);
    }

    public function testGenerateFromOriginalFile()
    {
        $findSequence = (static fn (Tokens $tokens) => $tokens->findSequence([
            [T_PRIVATE, 'private'],
            [T_VARIABLE, '$hoge'],
        ]));

        $this->entityProxyService->generate([__DIR__], [], $this->tempOutputDir);

        $generatedFile = $this->tempOutputDir.'/src/Eccube/Entity/Product.php';
        $this->assertFileExists($generatedFile);

        $tokens = Tokens::fromCode(file_get_contents($generatedFile));
        // private $hoge;がないことを確認
        $this->assertNull($findSequence($tokens));

        // private $hoge;を挿入
        $additionalVariableTokens = [
            new Token([T_WHITESPACE, PHP_EOL.'    ']),
            new Token([T_PRIVATE, 'private']),
            new Token([T_WHITESPACE, ' ']),
            new Token([T_VARIABLE, '$hoge']),
            new Token(';'),
            new Token([T_WHITESPACE, PHP_EOL]),
        ];

        $classTokens = $tokens->findSequence([[T_CLASS], [T_STRING]]);
        $classTokenEnd = $tokens->getNextTokenOfKind(array_keys($classTokens)[0], ['{']);
        $tokens->insertAt($classTokenEnd + 1, $additionalVariableTokens);
        $newCode = $tokens->generateCode();
        $newTokens = Tokens::fromCode($newCode);

        // private $hoge;が存在することを確認
        $this->assertNotNull($findSequence($newTokens));

        // 再生成する
        file_put_contents($generatedFile, $newCode);
        $this->entityProxyService->generate([__DIR__], [], $this->tempOutputDir);
        $regeneratedTokens = Tokens::fromCode(file_get_contents($generatedFile));

        // private $hoge;が存在しないことを確認
        $this->assertNull($findSequence($regeneratedTokens));
    }

    public function testGenerateExcluded()
    {
        $this->entityProxyService->generate([__DIR__], [], $this->tempOutputDir);

        $generatedFile = $this->tempOutputDir.'/src/Eccube/Entity/Product.php';
        $this->assertFileExists($generatedFile);

        $tokens = Tokens::fromCode(file_get_contents($generatedFile));
        $traitTokens = [
            [CT::T_USE_TRAIT],
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_ProductTrait'],
        ];

        $this->assertNotNull($tokens->findSequence($traitTokens), 'Traitはあるはず');

        // 除外して生成
        $this->entityProxyService->generate([], [__DIR__], $this->tempOutputDir);
        $tokens = Tokens::fromCode(file_get_contents($generatedFile));
        $this->assertNull($tokens->findSequence($traitTokens), 'Traitが外されているはず');
    }

    public function testAddTrait()
    {
        $entityTokens = Tokens::fromCode(<<< EOT
<?php
class EntityProxyServiceTest_Entity extends \\Eccube\\Entity\\AbstractEntity
{
}
EOT
        );
        $method = new \ReflectionMethod(EntityProxyService::class, 'addTrait');
        $method->invoke($this->entityProxyService, $entityTokens, '\\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait');

        $traitTokens = [
            [CT::T_USE_TRAIT],
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_Trait'],
        ];

        $this->assertNotNull($entityTokens->findSequence($traitTokens), 'Traitはあるはず');
    }

    public function testAddMoreTrait()
    {
        $entityTokens = Tokens::fromCode(<<< EOT
<?php
class EntityProxyServiceTest_Entity extends \\Eccube\\Entity\\AbstractEntity
{
    use \\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait;
}
EOT
        );
        $method = new \ReflectionMethod(EntityProxyService::class, 'addTrait');
        $method->invoke($this->entityProxyService, $entityTokens, '\\Eccube\\Tests\\Service\\EntityProxyServiceTest_ExTrait');

        $traitTokens = [
            [CT::T_USE_TRAIT],
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_Trait'],
            ',',
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_ExTrait'],
        ];

        $this->assertNotNull($entityTokens->findSequence($traitTokens), 'Traitはあるはず');
    }

    public function testRemoveTrait()
    {
        $entityTokens = Tokens::fromCode(<<< EOT
<?php
class EntityProxyServiceTest_Entity extends \\Eccube\\Entity\\AbstractEntity
{
    use \\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait, \\Eccube\\Tests\\Service\\EntityProxyServiceTest_ExTrait;
}
EOT
        );
        $method = new \ReflectionMethod(EntityProxyService::class, 'removeTrait');
        $method->invoke($this->entityProxyService, $entityTokens, '\\Eccube\\Tests\\Service\\EntityProxyServiceTest_ExTrait');

        $traitTokens = [
            [CT::T_USE_TRAIT],
            [T_NS_SEPARATOR],
            [T_STRING, 'Eccube'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Tests'],
            [T_NS_SEPARATOR],
            [T_STRING, 'Service'],
            [T_NS_SEPARATOR],
            [T_STRING, 'EntityProxyServiceTest_Trait'],
            ';',
        ];

        $this->assertNotNull($entityTokens->findSequence($traitTokens), 'Traitが削除されているはず');
    }

    public function testRemoveLastTrait()
    {
        $entityTokens = Tokens::fromCode(<<< EOT
<?php
class EntityProxyServiceTest_Entity extends \\Eccube\\Entity\\AbstractEntity
{
    use \\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait;
}
EOT
        );
        $method = new \ReflectionMethod(EntityProxyService::class, 'removeTrait');
        $method->invoke($this->entityProxyService, $entityTokens, '\\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait');

        $this->assertNull($entityTokens->getNextTokenOfKind(0, [CT::T_USE_TRAIT]), 'Traitのuse句が削除されているはず');
    }

    public function testRemoveTraitWhenImportedTrait()
    {
        $entityTokens = Tokens::fromCode(<<< EOT
<?php

use Eccube\\Entity\\PointTrait;

class EntityProxyServiceTest_Entity extends \\Eccube\\Entity\\AbstractEntity
{
    use PointTrait, \\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait;
}
EOT
        );
        $method = new \ReflectionMethod(EntityProxyService::class, 'removeTrait');
        $method->invoke($this->entityProxyService, $entityTokens, '\\Eccube\\Tests\\Service\\EntityProxyServiceTest_Trait');

        $traitTokens = [
            [CT::T_USE_TRAIT],
            [T_STRING, 'PointTrait'],
            ';',
        ];

        $this->assertNotNull($entityTokens->findSequence($traitTokens), 'PointTraitが残るはず');
    }

    /**
     * プロジェクトディレクトリが `/src` や `/app` のようにパスの途中にも現れる名前でも、先頭の 1 つだけを取り除く.
     */
    #[DataProvider(methodName: 'provide_remove_project_dir_prefix_patterns')]
    public function testRemoveProjectDirPrefix(string $path, string $projectDir, string $expected)
    {
        $method = new \ReflectionMethod(EntityProxyService::class, 'removeProjectDirPrefix');

        $this->assertSame($expected, $method->invoke($this->entityProxyService, $path, $projectDir));
    }

    public static function provide_remove_project_dir_prefix_patterns(): array
    {
        return [
            'ディレクトリ名がパスの途中にも現れる (/src)' => ['/src/src/Eccube/Entity/Product.php', '/src', '/src/Eccube/Entity/Product.php'],
            'ディレクトリ名がパスの途中にも現れる (/app)' => ['/app/app/Customize/Entity/Foo.php', '/app', '/app/Customize/Entity/Foo.php'],
            '通常のディレクトリ' => ['/var/www/html/src/Eccube/Entity/Product.php', '/var/www/html', '/src/Eccube/Entity/Product.php'],
            'プロジェクトディレクトリの外のパスはそのまま' => ['/other/src/Eccube/Entity/Product.php', '/var/www/html', '/other/src/Eccube/Entity/Product.php'],
        ];
    }
}

#[EntityExtension(Product::class)]
trait EntityProxyServiceTest_ProductTrait
{
    public $testProperty;
}
