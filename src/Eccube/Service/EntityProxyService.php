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

namespace Eccube\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Attribute\EntityExtension;
use Eccube\Common\EccubeConfig;
use PhpCsFixer\Tokenizer\CT;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;

class EntityProxyService
{
    /**
     * EntityProxyService constructor.
     */
    public function __construct(protected EntityManagerInterface $entityManager, protected EccubeConfig $eccubeConfig)
    {
    }

    /**
     * EntityのProxyを生成します。
     *
     * @param array<int, string> $includesDirs Proxyに含めるTraitがあるディレクトリ一覧
     * @param array<int, string> $excludeDirs Proxyから除外するTraitがあるディレクトリ一覧
     * @param string $outputDir 出力先
     * @param OutputInterface|null $output ログ出力
     *
     * @return array<string> 生成したファイルのリスト
     *
     * @throws \ReflectionException
     */
    public function generate(array $includesDirs, array $excludeDirs, string $outputDir, ?OutputInterface $output = null): array
    {
        $output ??= new ConsoleOutput();

        $generatedFiles = [];

        [$addTraits, $removeTrails] = $this->scanTraits([$includesDirs, $excludeDirs]);
        $targetEntities = array_unique(array_merge(array_keys($addTraits), array_keys($removeTrails)));

        // プロキシファイルの生成
        foreach ($targetEntities as $targetEntity) {
            $traits = $addTraits[$targetEntity] ?? [];
            /** @var class-string $targetEntity */
            $fileName = $this->originalEntityPath($targetEntity);
            $baseName = basename($fileName);
            $entityTokens = Tokens::fromCode(file_get_contents($fileName));

            if (!str_contains($fileName, 'app/proxy/entity')) {
                $this->removeClassExistsBlock($entityTokens); // remove class_exists block
            } else {
                // Remove to duplicate path of /app/proxy/entity
                $fileName = str_replace('/app/proxy/entity', '', $fileName);
            }

            if (isset($removeTrails[$targetEntity])) {
                foreach ($removeTrails[$targetEntity] as $trait) {
                    $this->removeTrait($entityTokens, $trait);
                }
            }

            foreach ($traits as $trait) {
                $this->addTrait($entityTokens, $trait);
            }
            $projectDir = str_replace('\\', '/', $this->eccubeConfig->get('kernel.project_dir'));

            // baseDir e.g. /src/Eccube/Entity and /app/Plugin/PluginCode/Entity
            $baseDir = $this->removeProjectDirPrefix(str_replace($baseName, '', $fileName), $projectDir);
            if (!file_exists($outputDir.$baseDir)) {
                mkdir($outputDir.$baseDir, 0755, true);
            }

            $file = ltrim($this->removeProjectDirPrefix($fileName, $projectDir), '/');
            $code = $entityTokens->generateCode();
            $generatedFiles[] = $outputFile = $outputDir.'/'.$file;

            file_put_contents($outputFile, $code);
            $output->writeln('gen -> '.$outputFile);
        }

        return $generatedFiles;
    }

    /**
     * パスの先頭にあるプロジェクトディレクトリだけを取り除きます.
     *
     * str_replace() だと、`/src` や `/app` のようにパスの途中にも現れる名前のとき、
     * `/src/src/Eccube` の 2 つ目の `/src` まで消えてしまう.
     */
    private function removeProjectDirPrefix(string $path, string $projectDir): string
    {
        return str_starts_with($path, $projectDir) ? substr($path, strlen($projectDir)) : $path;
    }

    /**
     * Entityの元のソースファイルのパスを返します.
     *
     * @param class-string $entityClassName EntityのFQCN
     *
     * @return string 元のソースファイルのパス
     *
     * @throws \ReflectionException
     */
    private function originalEntityPath(string $entityClassName): string
    {
        $projectDir = rtrim(str_replace('\\', '/', $this->eccubeConfig->get('kernel.project_dir')), '/');
        $originalPath = null;

        if (preg_match('/\AEccube\\\\Entity\\\\(.+)\z/', $entityClassName, $matches)) {
            $pathToEntity = str_replace('\\', '/', $matches[1]);
            $originalPath = sprintf('%s/src/Eccube/Entity/%s.php', $projectDir, $pathToEntity);
        } elseif (preg_match('/\ACustomize\\\\Entity\\\\(.+)\z/', $entityClassName, $matches)) {
            $pathToEntity = str_replace('\\', '/', $matches[1]);
            $originalPath = sprintf('%s/app/Customize/Entity/%s.php', $projectDir, $pathToEntity);
        } elseif (preg_match('/\APlugin\\\\([^\\\\]+)\\\\Entity\\\\(.+)\z/', $entityClassName, $matches)) {
            $pathToEntity = str_replace('\\', '/', $matches[2]);
            $originalPath = sprintf('%s/app/Plugin/%s/Entity/%s.php', $projectDir, $matches[1], $pathToEntity);
        }

        if ($originalPath !== null && file_exists($originalPath)) {
            return $originalPath;
        }

        $rc = new \ReflectionClass($entityClassName);

        return str_replace('\\', '/', $rc->getFileName());
    }

    /**
     * 複数のディレクトリセットをスキャンしてディレクトリセットごとのEntityとTraitのマッピングを返します.
     *
     * @param array<int, array<int, string>> $dirSets スキャン対象ディレクトリリストの配列
     *
     * @return array<int, array<string, array<int, string>>> ディレクトリセットごとのEntityとTraitのマッピング
     *
     * @throws \ReflectionException
     */
    private function scanTraits(array $dirSets): array
    {
        // ディレクトリセットごとのファイルをロードしつつ一覧を作成
        $includedFileSets = [];
        foreach ($dirSets as $dirSet) {
            $includedFiles = [];
            $dirs = array_filter($dirSet, file_exists(...));
            if (!empty($dirs)) {
                $files = Finder::create()
                    ->in($dirs)
                    ->name('*.php')
                    ->files();

                foreach ($files as $file) {
                    $realPath = $file->getRealPath();
                    $includedFiles[] = $realPath;
                    // 既にProxy等でロード済みのEntityクラスを再度require_onceすると
                    // "Cannot redeclare class" になるため、宣言済みならスキップする.
                    // 対象は Entity ディレクトリ配下 (app/Plugin/*/Entity, app/Customize/Entity) に限定する.
                    // Plugin が同梱するライブラリ (例: phpseclib) 等の非Entityファイルは
                    // 偽のFQCNを組み立てないよう対象外とし、従来どおり require_once する.
                    $normalized = str_replace('\\', '/', $realPath);
                    if (preg_match('#/app/(Customize/Entity/[^.]+|Plugin/[^/]+/Entity/[^.]+)\.php$#', $normalized, $matches)) {
                        $fqcn = str_replace('/', '\\', $matches[1]);
                        if (class_exists($fqcn, false)) {
                            continue;
                        }
                    }
                    require_once $realPath;
                }
            }
            $includedFileSets[] = $includedFiles;
        }

        $declaredTraits = array_map(fn ($fqcn) =>
            // FQCNが'\'で始まるように正規化
            str_starts_with($fqcn, '\\') ? $fqcn : '\\'.$fqcn, get_declared_traits());

        // ディレクトリセットに含まれるTraitの一覧を作成
        $traitSets = array_map(fn () => [], $dirSets);
        foreach ($declaredTraits as $className) {
            $rc = new \ReflectionClass($className);
            $sourceFile = $rc->getFileName();
            foreach ($includedFileSets as $index => $includedFiles) {
                if (in_array($sourceFile, $includedFiles)) {
                    $traitSets[$index][] = $className;
                }
            }
        }

        // TraitをEntityごとにまとめる
        $proxySets = [];
        foreach ($traitSets as $traits) {
            $proxies = [];
            foreach ($traits as $trait) {
                $rc = new \ReflectionClass($trait);
                foreach ($rc->getAttributes(EntityExtension::class, \ReflectionAttribute::IS_INSTANCEOF) as $attr) {
                    /** @var EntityExtension $inst */
                    $inst = $attr->newInstance();
                    $class = ltrim(str_replace('\\\\', '\\', $inst->value), '\\');
                    $proxies[$class][] = $trait;
                }
            }
            $proxySets[] = $proxies;
        }

        return $proxySets;
    }

    /**
     * EntityにTraitを追加.
     *
     * @param Tokens $entityTokens Tokens Entityのトークン
     * @param string $trait 追加するTraitのFQCN
     */
    private function addTrait(Tokens $entityTokens, string $trait): void
    {
        $newTraitTokens = $this->convertTraitNameToTokens($trait);

        // Traitのuse句があるかどうか
        $useTraitIndex = $entityTokens->getNextTokenOfKind(0, [[CT::T_USE_TRAIT]]);
        if (empty($newTraitTokens)) {
            throw new \InvalidArgumentException('Trait name is invalid.');
        }

        if ($useTraitIndex > 0) {
            $useTraitEndIndex = $entityTokens->getNextTokenOfKind($useTraitIndex, [';']);
            $alreadyUseTrait = $entityTokens->findSequence($newTraitTokens, $useTraitIndex, $useTraitEndIndex);
            if (is_null($alreadyUseTrait)) {
                $entityTokens->insertAt($useTraitEndIndex, array_merge(
                    [new Token(','), new Token([T_WHITESPACE, ' '])],
                    $newTraitTokens
                ));
            }
        } else {
            $useTraitTokens = array_merge(
                [
                    new Token([T_WHITESPACE, PHP_EOL.'    ']),
                    new Token([CT::T_USE_TRAIT, 'use']),
                    new Token([T_WHITESPACE, ' ']),
                ],
                $newTraitTokens,
                [new Token(';'), new Token([T_WHITESPACE, PHP_EOL])]);

            // `class X extends AbstractEntity {`の後にtraitを追加
            $classTokens = $entityTokens->findSequence([[T_CLASS], [T_STRING]]);
            $classTokenEnd = $entityTokens->getNextTokenOfKind(array_keys($classTokens)[0], ['{']);
            $entityTokens->insertAt($classTokenEnd + 1, $useTraitTokens);
        }
    }

    /**
     * EntityからTraitを削除.
     *
     * @param Tokens $entityTokens Tokens Entityのトークン
     * @param string $trait  削除するTraitのFQCN
     */
    private function removeTrait(Tokens $entityTokens, string $trait): void
    {
        $useTraitIndex = $entityTokens->getNextTokenOfKind(0, [[CT::T_USE_TRAIT]]);
        if ($useTraitIndex > 0) {
            $useTraitEndIndex = $entityTokens->getNextTokenOfKind($useTraitIndex, [';']);
            $traitsTokens = array_slice($entityTokens->toArray(), $useTraitIndex + 1, $useTraitEndIndex - $useTraitIndex - 1);

            // Trait名の配列に変換
            $traitNames = explode(',', implode('', array_map(fn ($token) => $token->getContent(), array_filter($traitsTokens, fn ($token) => $token->getId() != T_WHITESPACE))));

            // 削除対象を取り除く
            foreach ($traitNames as $i => $name) {
                if ($name === $trait) {
                    unset($traitNames[$i]);
                }
            }

            // use句をすべて削除
            $entityTokens->clearRange($useTraitIndex, $useTraitEndIndex + 1);

            // traitを追加し直す
            foreach ($traitNames as $t) {
                $this->addTrait($entityTokens, $t);
            }
        }
    }

    /**
     * trait名をトークンに変換する
     *
     * trait名は以下の2形式で引数に渡される
     * - プラグインのTrait -> \Plugin\Xxx\Entity\XxxTrait
     * - 本体でuseされているTrait -> PointTrait
     *
     * @return array<int, Token>|Token[]
     */
    private function convertTraitNameToTokens(string $name): array
    {
        $result = [];
        $i = 0;
        foreach (explode('\\', $name) as $part) {
            // プラグインのtraitの場合は、0番目は空文字
            // 本体でuseされているtraitは0番目にtrait名がくる
            if ($part) {
                // プラグインのtraitの場合はFQCNにする
                if ($i > 0) {
                    $result[] = new Token([T_NS_SEPARATOR, '\\']);
                }
                $result[] = new Token([T_STRING, $part]);
            }
            $i++;
        }

        return $result;
    }

    /**
     * remove block to 'if (!class_exists(<class name>)) { }'
     */
    private function removeClassExistsBlock(Tokens $entityTokens): void
    {
        $startIndex = $entityTokens->getNextTokenOfKind(0, [[T_IF]]);
        $classIndex = $entityTokens->getNextTokenOfKind(0, [[T_CLASS]]);
        if ($startIndex > 0 && $startIndex < $classIndex) { // if statement before class
            $blockStartIndex = $entityTokens->getNextTokenOfKind($startIndex, ['{']);
            $blockEndIndex = $entityTokens->findBlockEnd(Tokens::BLOCK_TYPE_CURLY_BRACE, $blockStartIndex);

            $entityTokens->clearRange($startIndex, $blockStartIndex);
            $entityTokens->clearRange($blockEndIndex, $blockEndIndex + 1);
        }
    }
}
