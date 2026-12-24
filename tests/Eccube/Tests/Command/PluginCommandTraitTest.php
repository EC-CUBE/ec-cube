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

namespace Eccube\Tests\Command;

use Eccube\Command\PluginCommandTrait;
use Eccube\Command\PluginEnableCommand;
use Eccube\Common\EccubeConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * プラグインコマンドのキャッシュ削除を検証する.
 *
 * 失敗は, bin/console が存在しないディレクトリを cwd に渡して再現する.
 */
final class PluginCommandTraitTest extends TestCase
{
    private ?string $projectDir = null;

    protected function tearDown(): void
    {
        if (null !== $this->projectDir) {
            (new Filesystem())->remove($this->projectDir);
        }
        parent::tearDown();
    }

    public function testClearCacheReturnsFalseAndGuidesManualOperation(): void
    {
        $tester = new CommandTester($this->createProbeCommand(sys_get_temp_dir()));

        $this->assertSame(PluginEnableCommand::EXIT_MANUAL_ACTION_REQUIRED, $tester->execute([], ['decorated' => false]));
        $this->assertStringContainsString('bin/console cache:clear --no-warmup', $tester->getDisplay());
    }

    /**
     * Web サーバーが使う debug=false のコンテナが残ると, プラグインの有効化・無効化が画面へ反映されない.
     */
    public function testClearCacheTargetsNonDebugContainer(): void
    {
        $projectDir = $this->createProjectDir();
        $tester = new CommandTester($this->createProbeCommand($projectDir));

        $this->assertSame(Command::SUCCESS, $tester->execute([], ['decorated' => false]));
        $this->assertSame(
            ['cache:clear', '--no-warmup', '--no-debug'],
            file($projectDir.'/arguments.txt', FILE_IGNORE_NEW_LINES)
        );
    }

    /**
     * 子プロセスは実行中のコンテナのディレクトリも削除するため, 後から遅延読み込みすると異常終了する.
     */
    public function testClearCacheLoadsTerminateListenersBeforeClearing(): void
    {
        $projectDir = $this->createProjectDir();
        $clearedWhenLoaded = null;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ConsoleEvents::TERMINATE, [
            static function () use ($projectDir, &$clearedWhenLoaded): object {
                $clearedWhenLoaded = file_exists($projectDir.'/arguments.txt');

                return new class {
                    public function onConsoleTerminate(): void
                    {
                    }
                };
            },
            'onConsoleTerminate',
        ]);

        $tester = new CommandTester($this->createProbeCommand($projectDir, $eventDispatcher));

        $this->assertSame(Command::SUCCESS, $tester->execute([], ['decorated' => false]));
        $this->assertFileExists($projectDir.'/arguments.txt');
        $this->assertFalse($clearedWhenLoaded, '終了時のリスナーは cache:clear の実行前に読み込む');
    }

    public function testManualActionExitCodeDoesNotCollideWithSymfonyReservedCodes(): void
    {
        // 定数はトレイトに定義しているため, 使用側のコマンドクラス経由で参照する
        $this->assertSame(3, PluginEnableCommand::EXIT_MANUAL_ACTION_REQUIRED);
        $this->assertNotSame(Command::SUCCESS, PluginEnableCommand::EXIT_MANUAL_ACTION_REQUIRED);
        $this->assertNotSame(Command::FAILURE, PluginEnableCommand::EXIT_MANUAL_ACTION_REQUIRED);
        $this->assertNotSame(Command::INVALID, PluginEnableCommand::EXIT_MANUAL_ACTION_REQUIRED);
    }

    /**
     * 渡された引数を arguments.txt へ記録するだけの bin/console を持つディレクトリを作る.
     */
    private function createProjectDir(): string
    {
        $this->projectDir = sys_get_temp_dir().'/eccube-clear-cache-'.bin2hex(random_bytes(8));

        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->projectDir.'/bin/console', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > arguments.txt\n");
        $filesystem->chmod($this->projectDir.'/bin/console', 0755);

        return $this->projectDir;
    }

    private function createProbeCommand(string $projectDir, ?EventDispatcherInterface $eventDispatcher = null): Command
    {
        $eccubeConfig = $this->createMock(EccubeConfig::class);
        $eccubeConfig->method('get')->with('kernel.project_dir')->willReturn($projectDir);

        $command = new class('eccube:tests:clear-cache') extends Command {
            use PluginCommandTrait;

            #[\Override]
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return $this->clearCache(new SymfonyStyle($input, $output)) ? 0 : self::EXIT_MANUAL_ACTION_REQUIRED;
            }
        };
        $command->setEccubeConfig($eccubeConfig);
        if (null !== $eventDispatcher) {
            $command->setEventDispatcher($eventDispatcher);
        }

        return $command;
    }
}
