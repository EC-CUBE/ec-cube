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

namespace Eccube\Command\Content;

use Eccube\Common\EccubeConfig;
use Eccube\Exception\ContentWriteException;
use Eccube\Service\Content\ContentResult;
use Eccube\Service\Content\ContentStatus;
use Eccube\Util\CacheUtil;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * コンテンツ操作コマンドの共通処理.
 *
 * 入出力 (stdin / --format / --dry-run) と終了コード, キャッシュの削除を担う.
 */
trait ContentCommandTrait
{
    /**
     * 本処理は完了したが, 手動での操作が必要な状態を表す終了コード.
     *
     * PluginCommandTrait::EXIT_MANUAL_ACTION_REQUIRED と同じ意味づけ.
     * (2 は Symfony の Command::INVALID が使用済みのため避ける)
     */
    public const EXIT_MANUAL_ACTION_REQUIRED = 3;

    /**
     * @var list<string>
     */
    private const FORMATS = ['table', 'json'];

    /**
     * 差分表示の上限行数.
     */
    private const DIFF_MAX_LINES = 100;

    protected CacheUtil $cacheUtil;

    protected EccubeConfig $eccubeConfig;

    #[Required]
    public function setCacheUtil(CacheUtil $cacheUtil): void
    {
        $this->cacheUtil = $cacheUtil;
    }

    #[Required]
    public function setEccubeConfig(EccubeConfig $eccubeConfig): void
    {
        $this->eccubeConfig = $eccubeConfig;
    }

    protected function addFormatOption(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, sprintf('出力形式 (%s)', implode('|', self::FORMATS)), 'table');
    }

    /**
     * 本文の入力と, 副作用を制御するオプションを追加する.
     *
     * @param bool $cacheClearable 更新の反映にキャッシュの削除が要るか.
     *                             静的ファイル (html/user_data 配下) はキャッシュを介さないため false にする
     */
    protected function addWriteOptions(bool $cacheClearable = true): void
    {
        $this
            ->addOption('body', null, InputOption::VALUE_REQUIRED, '本文. "-" を指定すると標準入力から読み込む')
            ->addOption('body-file', null, InputOption::VALUE_REQUIRED, '本文を読み込むファイルのパス')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, '変更内容を表示するだけで適用しない');
        if ($cacheClearable) {
            $this->addOption('no-cache-clear', null, InputOption::VALUE_NONE, 'キャッシュの削除を省略する');
        }
        $this->addFormatOption();
    }

    protected function isValidFormat(string $format): bool
    {
        return in_array($format, self::FORMATS, true);
    }

    protected function invalidFormat(SymfonyStyle $io): void
    {
        $io->error(sprintf('--format は %s のいずれかで指定してください.', implode(' / ', self::FORMATS)));
    }

    /**
     * ファイルの操作に失敗したことを, 対処方法を添えて表示する.
     *
     * 権限を分離した構成では app/template や html/user_data は CLI ユーザーの所有 (レーン S) となり,
     * Web サーバーのユーザーで実行すると書き込みだけが失敗する. 実行ユーザーの誤りが
     * 最も多い原因のため, 確認手段を案内する.
     */
    protected function reportWriteFailure(SymfonyStyle $io, string $summary, ContentWriteException $e): int
    {
        $io->error([
            $summary,
            $e->getMessage(),
            '書き込み先 (レーン S) を所有するユーザーで実行してください.'
            .' 期待値と実際の所有者は bin/console eccube:doctor:permissions で確認できます.',
        ]);

        return 1;
    }

    /**
     * --body / --body-file から本文を取得する.
     *
     * どちらも指定されていない場合は null を返す (現在の内容を維持する).
     *
     * @throws \InvalidArgumentException 両方が指定された場合, またはファイルを読めない場合
     */
    protected function readBody(InputInterface $input, string $bodyOption = 'body', string $fileOption = 'body-file'): ?string
    {
        $body = $input->getOption($bodyOption);
        $file = $input->getOption($fileOption);

        if (null !== $body && null !== $file) {
            throw new \InvalidArgumentException(sprintf('--%s と --%s は同時に指定できません.', $bodyOption, $fileOption));
        }

        if (null !== $file) {
            if (!is_file((string) $file) || !is_readable((string) $file)) {
                throw new \InvalidArgumentException(sprintf('ファイルを読み込めません: %s', (string) $file));
            }

            // 失敗時の false を空文字列へ丸めない. 丸めるとテンプレートを空で上書きしてしまう
            // (メールテンプレートは MailType に NotBlank が無いため検証でも止まらない).
            $contents = file_get_contents((string) $file);
            if (false === $contents) {
                throw new \InvalidArgumentException(sprintf('ファイルを読み込めません: %s', (string) $file));
            }

            return $contents;
        }

        if ('-' === $body) {
            return $this->readStdin($input);
        }

        return null === $body ? null : (string) $body;
    }

    /**
     * @throws \InvalidArgumentException 標準入力を読めない場合
     */
    private function readStdin(InputInterface $input): string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        $stream ??= \STDIN;

        // readBody() と同じ理由で false を空文字列へ丸めない
        $contents = stream_get_contents($stream);
        if (false === $contents) {
            throw new \InvalidArgumentException('標準入力を読み込めません.');
        }

        return $contents;
    }

    /**
     * テンプレートの更新を反映するためキャッシュを削除する.
     *
     * 権限を分離した構成では build ディレクトリを CLI から削除できないため,
     * その場合は本処理を完了させたうえで手動実行を案内する.
     *
     * 案内は標準エラー出力へ書く. --format=json の標準出力は結果の JSON だけにする必要があるため.
     *
     * @return bool すべて削除できた場合 true
     */
    protected function clearContentCache(SymfonyStyle $io): bool
    {
        $io = $io->getErrorStyle();

        // 削除の可否は実行前に判定する. 権限が無い場合, 削除処理は例外にはならず
        // 単に対象が残る (CacheUtil::clearTwigCache / cache:pool:clear).
        $buildDir = rtrim((string) $this->eccubeConfig->get('kernel.build_dir'), '/');
        $runtimeDir = rtrim((string) $this->eccubeConfig->get('eccube_runtime_dir'), '/');
        $buildTwigDir = $buildDir.'/twig';
        $runtimeTwigDir = $runtimeDir.'/twig';
        $poolDir = $runtimeDir.'/pools';

        $buildTwigClearable = !is_dir($buildTwigDir) || is_writable($buildDir);
        // ディレクトリの削除には親ディレクトリの書き込み権限が必要になる
        $runtimeTwigClearable = !is_dir($runtimeTwigDir) || is_writable($runtimeDir);
        $poolClearable = !is_dir($poolDir) || is_writable($poolDir);

        $this->cacheUtil->clearTwigCache();
        $this->cacheUtil->clearDoctrineCache();

        $cleared = true;

        if (!$buildTwigClearable) {
            $io->warning([
                sprintf('%s を削除できないため, 更新したテンプレートが反映されません.', $buildTwigDir),
                '書き込み権限のあるユーザーで bin/console eccube:cache:build を実行してください.',
            ]);
            $cleared = false;
        }

        // 実行時キャッシュは Web サーバー所有 (レーン W) のため, CLI からは削除できない.
        // twig と cache pool で削除の手段が違うため, 案内も分ける.
        if (!$runtimeTwigClearable) {
            // cache:pool:clear は cache pool だけが対象で, このディレクトリには触れない.
            $io->warning([
                sprintf('%s を削除できないため, 更新したテンプレートが反映されないことがあります.', $runtimeTwigDir),
                '管理画面のキャッシュ管理から削除するか, Web サーバーのユーザーで次を実行してください'
                .' (bin/console cache:pool:clear は cache pool のみが対象で, このディレクトリは削除しません).',
                sprintf('    rm -rf %s', $runtimeTwigDir),
            ]);
            $cleared = false;
        }

        if (!$poolClearable) {
            $io->warning([
                sprintf('%s を削除できないため, 実行時キャッシュに古い内容が残ります.', $poolDir),
                sprintf(
                    'Web サーバーのユーザーで bin/console cache:pool:clear %s を実行するか, 管理画面のキャッシュ管理から削除してください.',
                    CacheUtil::DOCTRINE_APP_CACHE_KEY
                ),
            ]);
            $cleared = false;
        }

        return $cleared;
    }

    /**
     * コンテナの再構築が必要なことを案内する.
     *
     * twig の名前空間 (@PluginCode) に登録されるディレクトリはコンテナのコンパイル時に決まる.
     * 上書き用ディレクトリが登録される前は, テンプレートのキャッシュを消しても反映されない.
     * コンテナの再構築は build ディレクトリへの書き込みを伴い, 権限を分離した構成では
     * 実行ユーザーによって失敗するため, ここでは実行せず案内にとどめる.
     *
     * 案内は標準エラー出力へ書く (clearContentCache() と同じ理由). 要否は JSON の
     * container_rebuild_required でも受け取れる.
     */
    protected function reportContainerRebuildRequired(SymfonyStyle $io): void
    {
        $io->getErrorStyle()->warning([
            'テンプレートの上書き用ディレクトリがまだ twig に登録されていないため, コンテナを再構築するまで更新したテンプレートが反映されません.',
            '書き込み権限のあるユーザーで bin/console eccube:cache:build を実行してください.',
        ]);
    }

    protected function renderResult(SymfonyStyle $io, OutputInterface $output, string $format, ContentResult $result, bool $dryRun): void
    {
        if ('json' === $format) {
            $data = ['dry_run' => $dryRun] + $result->toArray();
            if ($dryRun) {
                // ファイルを書き出さないため, 再構築の要否は判定できない
                unset($data['container_rebuild_required']);
            }
            $output->writeln((string) json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ));

            return;
        }

        foreach ($result->fieldChanges as $field => [$before, $after]) {
            $io->writeln(sprintf('  %s: %s -> %s', $field, self::inline($before), self::inline($after)));
        }
        foreach ($result->fileChanges as $path => [$before, $after]) {
            $this->renderFileDiff($io, $path, $before, $after);
        }
        foreach ($result->removedPaths as $path) {
            $io->writeln(sprintf('  removed: %s', $path));
        }

        $message = sprintf('%s: %s', $result->status->value, $result->identifier);
        if ($dryRun) {
            $io->note($message.' (dry-run のため適用していません)');

            return;
        }

        if (ContentStatus::Unchanged === $result->status) {
            $io->text($message);

            return;
        }

        $io->success($message);
    }

    /**
     * 変更前後の差分を表示する.
     *
     * 先頭・末尾の一致行を除いた範囲のみを出力する簡易差分.
     */
    private function renderFileDiff(SymfonyStyle $io, string $path, string $before, string $after): void
    {
        $io->writeln(sprintf('--- %s', $path));

        $beforeLines = '' === $before ? [] : explode("\n", $before);
        $afterLines = '' === $after ? [] : explode("\n", $after);

        $start = 0;
        while ($start < count($beforeLines) && $start < count($afterLines) && $beforeLines[$start] === $afterLines[$start]) {
            ++$start;
        }
        $endBefore = count($beforeLines) - 1;
        $endAfter = count($afterLines) - 1;
        while ($endBefore >= $start && $endAfter >= $start && $beforeLines[$endBefore] === $afterLines[$endAfter]) {
            --$endBefore;
            --$endAfter;
        }

        $lines = [];
        for ($i = $start; $i <= $endBefore; ++$i) {
            $lines[] = '<fg=red>- '.$beforeLines[$i].'</>';
        }
        for ($i = $start; $i <= $endAfter; ++$i) {
            $lines[] = '<fg=green>+ '.$afterLines[$i].'</>';
        }

        $total = count($lines);
        foreach (array_slice($lines, 0, self::DIFF_MAX_LINES) as $line) {
            $io->writeln($line);
        }
        if ($total > self::DIFF_MAX_LINES) {
            $io->writeln(sprintf('  ... (他 %d 行)', $total - self::DIFF_MAX_LINES));
        }
    }

    private static function inline(string $value): string
    {
        $value = str_replace("\n", ' ', $value);

        return mb_strlen($value) > 60 ? mb_substr($value, 0, 60).'...' : $value;
    }
}
