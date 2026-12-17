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

namespace Eccube\Doctrine\ORM\Mapping\Driver;

use Doctrine\Persistence\Mapping\MappingException;
use Eccube\Util\FilesystemUtil;
use Eccube\Util\StringUtil;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;

/**
 * 同じプロセス内で新しく生成されたProxyクラスからマッピングメタデータを抽出するためのAttributeDriver.
 *
 * 同じプロセス内で、Proxy元のEntityがロードされた後に同じFQCNを持つProxyをロードしようとすると、Fatalエラーが発生する.
 * このエラーを回避するために、新しく生成されたProxyクラスは一時的にクラス名を変更してからロードして、マッピングメタデータを抽出する.
 */
class ReloadSafeAttributeDriver extends TraitProxyAttributeDriver
{
    /**
     * @var array<int, string|false> 新しく生成されたProxyファイルのリスト
     */
    protected array $newProxyFiles;
    protected string $outputDir;

    /**
     * @param array<int, string> $newProxyFiles
     */
    public function setNewProxyFiles(array $newProxyFiles): void
    {
        $this->newProxyFiles = array_map(realpath(...), $newProxyFiles);
    }

    public function setOutputDir(string $outputDir): void
    {
        $this->outputDir = $outputDir;
    }

    /**
     * {@inheritdoc}
     *
     * @throws MappingException
     */
    #[\Override]
    public function getAllClassNames(): array
    {
        if ($this->classNames !== null) {
            return $this->classNames;
        }

        if (!$this->paths) {
            throw MappingException::pathRequiredForDriver(static::class);
        }

        foreach ($this->paths as $path) {
            if (!is_dir($path)) {
                throw MappingException::fileMappingDriversRequireConfiguredDirectoryPath($path);
            }

            $iterator = new \RegexIterator(
                new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::LEAVES_ONLY
                ),
                '/^.+'.preg_quote($this->fileExtension).'$/i',
                \RecursiveRegexIterator::GET_MATCH
            );

            foreach ($iterator as $file) {
                $sourceFile = $file[0];

                if (!preg_match('(^phar:)i', (string) $sourceFile)) {
                    $sourceFile = realpath($sourceFile);
                }

                foreach ($this->excludePaths as $excludePath) {
                    $exclude = str_replace('\\', '/', realpath($excludePath));
                    $current = str_replace('\\', '/', $sourceFile);

                    if (str_contains($current, $exclude)) {
                        continue 2;
                    }
                }

                $projectDir = realpath(__DIR__.'/../../../../../../');
                if ('\\' === DIRECTORY_SEPARATOR) {
                    $path = str_replace('\\', '/', $path);
                    $this->trait_proxies_directory = str_replace('\\', '/', $this->trait_proxies_directory);
                    $sourceFile = str_replace('\\', '/', $sourceFile);
                    $projectDir = str_replace('\\', '/', $projectDir);
                }

                // Replace /path/to/ec-cube to proxies path.
                // Entity/Master 等のサブディレクトリ配下のクラスでもProxyパスが正しく解決されるよう、
                // basename()でファイル名だけに丸めず$sourceFileのパス構造ごと変換する（Issue #5400 / #6273）.
                $proxyFile = FilesystemUtil::replacePathPrefix((string) $sourceFile, $projectDir, $this->trait_proxies_directory);
                if ($proxyFile !== $sourceFile && file_exists($proxyFile)) {
                    $sourceFile = $proxyFile;
                }

                $this->classNames = array_merge($this->classNames ?: [], $this->getClassNamesFromTokens($sourceFile));
            }
        }

        // 対象ディレクトリに Entity が 1 つも無い場合 (例: 標準構成の app/Customize/Entity) でも
        // null ではなく空配列を返す. MappingDriverChain::getAllClassNames() は戻り値を foreach するため,
        // null を返すと "foreach() argument must be of type array|object, null given" になる.
        $this->classNames ??= [];

        return $this->classNames;
    }

    /**
     * ソースコードを字句解析してクラス名を解決します.
     * 新しく生成されたProxyクラスの場合は、一時的にクラス名を変更したクラスを生成してロードします.
     *
     * @param string $sourceFile  ソースファイル
     *
     * @return array<int, string> ソースファイルに含まれるクラス名のリスト
     */
    private function getClassNamesFromTokens(string $sourceFile): array
    {
        $tokens = Tokens::fromCode(file_get_contents($sourceFile));
        $results = [];
        $currentIndex = 0;
        while ($currentIndex = $tokens->getNextTokenOfKind($currentIndex, [[T_CLASS]])) {
            $classNameTokenIndex = $tokens->getNextMeaningfulToken($currentIndex);
            if ($classNameTokenIndex) {
                $namespaceIndex = $tokens->getNextTokenOfKind(0, [[T_NAMESPACE]]);
                if ($namespaceIndex) {
                    $namespaceEndIndex = $tokens->getNextTokenOfKind($namespaceIndex, [';']);
                    $namespace = $tokens->generatePartialCode($tokens->getNextMeaningfulToken($namespaceIndex), $tokens->getPrevMeaningfulToken($namespaceEndIndex));
                    $className = $tokens[$classNameTokenIndex]->getContent();
                    $fqcn = $namespace.'\\'.$className;
                    if (class_exists($fqcn) && !$this->isTransient($fqcn)) {
                        $sourceFile = realpath($sourceFile);
                        if (in_array($sourceFile, $this->newProxyFiles)) {
                            $newClassName = $className.StringUtil::random(12);
                            $tokens[$classNameTokenIndex] = new Token([T_STRING, $newClassName]);
                            $newFilePath = $this->outputDir."{$newClassName}.php";
                            file_put_contents($newFilePath, $tokens->generateCode());
                            require_once $newFilePath;
                            $results[] = $namespace."\\{$newClassName}";
                        } else {
                            $results[] = $fqcn;
                        }
                    }
                }
            }
            $currentIndex++;
        }

        return $results;
    }
}
