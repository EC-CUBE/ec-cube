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

namespace Eccube\Service\Composer;

use Composer\Console\Application;
use Composer\InstalledVersions;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\Mapping\MappingException;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\BaseInfo;
use Eccube\Exception\PluginException;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Repository\PluginRepository;
use Eccube\Service\PluginContext;
use Eccube\Service\PluginService;
use Eccube\Service\SchemaService;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Class ComposerApiService
 */
class ComposerApiService implements ComposerServiceInterface
{
    private Application $consoleApplication;

    private ?string $workingDir = null;

    /**
     * @param \Closure(): PluginService $pluginServiceClosure PluginService が ComposerServiceInterface に依存しているため遅延取得する
     */
    public function __construct(
        protected EccubeConfig $eccubeConfig,
        private readonly BaseInfoRepository $baseInfoRepository,
        private readonly SchemaService $schemaService,
        private readonly PluginContext $pluginContext,
        private readonly PluginRepository $pluginRepository,
        #[AutowireServiceClosure(PluginService::class)]
        private readonly \Closure $pluginServiceClosure,
    ) {
    }

    /**
     * Run get info command
     *
     * @param string $pluginName format foo/bar or foo/bar:1.0.0 or "foo/bar 1.0.0"
     *
     * @return array<string|null, array<string|null, string>|string|null>
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function execInfo(string $pluginName, ?string $version): array
    {
        $output = $this->runCommand([
            'command' => 'info',
            'package' => $pluginName,
            'version' => $version,
            '--available' => true,
        ]);

        return OutputParser::parseInfo($output);
    }

    /**
     * Run execute command
     *
     * @param string $packageName format "foo/bar foo/bar:1.0.0"
     * @param OutputInterface|null $output
     * @param string|null $from
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function execRequire($packageName, $output = null, $from = null): string
    {
        $packageName = explode(' ', trim($packageName));

        $this->init(null, $packageName, $from);
        $this->execConfig('allow-plugins.symfony/flex', ['false']);

        try {
            return $this->runCommand([
                'command' => 'require',
                'packages' => $packageName,
                '--no-interaction' => true,
                '--profile' => true,
                '--prefer-dist' => true,
                '--update-with-dependencies' => true,
                '--no-scripts' => true,
                '--update-no-dev' => env('APP_ENV') === 'prod',
            ], $output, false);
        } finally {
            $this->execConfig('allow-plugins.symfony/flex', ['true']);
        }
    }

    /**
     * Run remove command
     *
     * @param string $packageName format "foo/bar foo/bar:1.0.0"
     * @param OutputInterface|null $output
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function execRemove($packageName, $output = null): string
    {
        $pluginCodes = $this->dropTableToExtra($packageName);
        [$managedCodes, $uninstallLog] = $this->uninstallPlugins($pluginCodes, $output);

        $packageName = explode(' ', trim($packageName));

        $this->init();
        $this->execConfig('allow-plugins.symfony/flex', ['false']);

        try {
            $log = $this->runCommand([
                'command' => 'remove',
                'packages' => $packageName,
                '--ignore-platform-reqs' => true,
                '--no-interaction' => true,
                '--profile' => true,
                '--no-scripts' => true,
                '--update-no-dev' => env('APP_ENV') === 'prod',
            ], $output, false);
        } finally {
            $this->execConfig('allow-plugins.symfony/flex', ['true']);
        }

        // プラグインのディレクトリは composer が削除する. アセットだけはここで削除する.
        // 事前のアンインストールの後に composer が失敗して再試行した場合は登録が外れているため, 登録の有無で絞らない
        foreach ($managedCodes as $code) {
            ($this->pluginServiceClosure)()->removeAssets($code);
        }

        return $uninstallLog.$log;
    }

    /**
     * Run update command
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function execUpdate(bool $dryRun, ?OutputInterface $output = null): void
    {
        $this->init();
        $this->execConfig('allow-plugins.symfony/flex', ['false']);

        try {
            $this->runCommand([
                'command' => 'update',
                '--no-interaction' => true,
                '--profile' => true,
                '--no-scripts' => true,
                '--dry-run' => $dryRun,
                '--no-dev' => env('APP_ENV') === 'prod',
            ], $output, false);
        } finally {
            $this->execConfig('allow-plugins.symfony/flex', ['true']);
        }
    }

    /**
     * Run install command
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function execInstall(bool $dryRun, ?OutputInterface $output = null): void
    {
        $this->init();
        $this->execConfig('allow-plugins.symfony/flex', ['false']);

        try {
            $this->runCommand([
                'command' => 'install',
                '--no-interaction' => true,
                '--profile' => true,
                '--no-scripts' => true,
                '--dry-run' => $dryRun,
                '--no-dev' => env('APP_ENV') === 'prod',
            ], $output, false);
        } finally {
            $this->execConfig('allow-plugins.symfony/flex', ['true']);
        }
    }

    /**
     * Get require
     *
     * @param string $packageName
     * @param string|null $version
     * @param callable $callback
     * @param string|null $typeFilter
     * @param int $level
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function foreachRequires($packageName, $version, $callback, $typeFilter = null, $level = 0): void
    {
        if (!str_contains($packageName, '/')) {
            return;
        }
        $info = $this->execInfo($packageName, $version);
        if (isset($info['requires'])) {
            foreach ($info['requires'] as $name => $version) {
                if (isset($info['type']) && $info['type'] === $typeFilter) {
                    $this->foreachRequires($name, $version, $callback, $typeFilter, $level + 1);
                    if (isset($info['descrip.'])) {
                        $info['description'] = $info['descrip.'];
                    }
                    if ($level) {
                        $callback($info);
                    }
                }
            }
        }
    }

    /**
     * Run get config information
     *
     * @param string $key
     * @param string[]|null $value
     *
     * @return array<int|string, array<int, string>>|null
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function execConfig($key, $value = null): ?array
    {
        $commands = [
            'command' => 'config',
            'setting-key' => $key,
            'setting-value' => $value,
            '--no-interaction' => true,
        ];
        if ($value) {
            $commands['setting-value'] = $value;
        }
        $output = $this->runCommand($commands, null, false);

        return OutputParser::parseConfig($output);
    }

    /**
     * Get config list
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getConfig(): array
    {
        $output = $this->runCommand([
            'command' => 'config',
            '--list' => true,
        ], null, false);

        return OutputParser::parseList($output);
    }

    /**
     * Set work dir
     */
    public function setWorkingDir(string $workingDir): void
    {
        $this->workingDir = $workingDir;
    }

    /**
     * Run composer command
     *
     * @param array<string, string|bool|array<string>|null> $commands
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     * @throws \Exception
     */
    public function runCommand(array $commands, ?OutputInterface $output = null, bool $init = true): string
    {
        if ($init) {
            $this->init();
        }
        $commands['--working-dir'] = $this->workingDir ?: $this->eccubeConfig['kernel.project_dir'];
        $commands['--no-ansi'] = true;
        $input = new ArrayInput($commands);
        $useBufferedOutput = $output === null;

        if ($useBufferedOutput) {
            $output = new BufferedOutput();
            ob_start(function ($buffer) use ($output) {
                $output->write($buffer);

                return null;
            });
        }

        $exitCode = $this->consoleApplication->run($input, $output);

        if ($useBufferedOutput) {
            ob_end_clean();
            /** @var BufferedOutput $output */
            $log = $output->fetch();
            if ($exitCode) {
                log_error($log);
                throw new PluginException($log);
            }
            log_info($log, $commands);

            return $log;
        } elseif ($exitCode) {
            throw new PluginException();
        }

        // $output が渡された場合は出力をバッファリングしないためログを返せない。
        // execRequire()/execRemove() の返り値型 (string) を満たすため空文字を返す。
        return '';
    }

    /**
     * Init composer console application
     *
     * @param string[] $packageName
     *
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    private function init(?BaseInfo $BaseInfo = null, array $packageName = [], ?string $from = null): void
    {
        $BaseInfo = $BaseInfo ?: $this->baseInfoRepository->get();

        set_time_limit(0);

        $composerMemory = $this->eccubeConfig['eccube_composer_memory_limit'];
        ini_set('memory_limit', $composerMemory);

        // Config for some environment
        putenv('COMPOSER_HOME='.$this->eccubeConfig['plugin_realdir'].'/.composer');
        $this->initConsole();
        $this->workingDir = $this->workingDir ?: $this->eccubeConfig['kernel.project_dir'];
        $url = $this->eccubeConfig['eccube_package_api_url'];
        $config = $this->getConfig();
        $eccube_repository = [
            'type' => 'composer',
            'url' => $url,
            'options' => [
                'http' => [
                    'header' => ['X-ECCUBE-KEY: '.$BaseInfo->getAuthenticationKey()],
                ],
            ],
        ];
        $exclude = [];
        if (array_key_exists('eccube', $config['repositories'])
            && array_key_exists('exclude', $config['repositories']['eccube'])) {
            $exclude = array_map(
                trim(...),
                explode(',', str_replace(['[', ']'], '', $config['repositories']['eccube']['exclude']))
            );
        }

        if ($from !== null) {
            $exclude = array_unique(array_merge($exclude, [trim(current($packageName))]));
            $this->execConfig('repositories.'.str_replace(['.', '/'], '', strtolower($from)), [json_encode([
                'type' => 'path',
                'url' => $from,
            ])]);
        }

        if (!empty($exclude)) {
            $eccube_repository['exclude'] = $exclude;
        }

        $this->execConfig('platform.php', [PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION]);
        $this->execConfig('repositories.eccube', [json_encode($eccube_repository)]);

        if (str_starts_with((string) $url, 'http://')) {
            $this->execConfig('secure-http', ['false']);
        }
        $this->initConsole();
    }

    private function initConsole(): void
    {
        $consoleApplication = new Application();
        $consoleApplication->resetComposer();
        $consoleApplication->setAutoExit(false);
        $this->consoleApplication = $consoleApplication;
    }

    /**
     * @throws PluginException
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    #[\Override]
    public function configureRepository(BaseInfo $BaseInfo): void
    {
        $this->init($BaseInfo);
    }

    /**
     * @return array<string, string> パッケージ名と, app/Plugin のディレクトリ名から求めたプラグインコードの対応
     *
     * @throws PluginException
     * @throws MappingException
     * @throws \ReflectionException
     */
    private function dropTableToExtra(string $packageNames): array
    {
        $projectRoot = $this->eccubeConfig->get('kernel.project_dir');
        $pluginCodes = [];

        foreach (explode(' ', trim($packageNames)) as $packageName) {
            $pluginCode = null;
            // 大文字小文字を区別するファイルシステムを考慮して, ディレクトリ名からプラグインコードを取得する
            foreach (glob($projectRoot.'/app/Plugin/*', GLOB_ONLYDIR) as $dir) {
                if (strtolower(basename($dir)) === strtolower(basename($packageName))) {
                    $pluginCode = basename($dir);
                    break;
                }
            }
            if ($pluginCode === null) {
                throw new PluginException($packageName.' not found');
            }

            $this->pluginContext->setCode($pluginCode);
            $this->pluginContext->setUninstall();

            foreach ($this->pluginContext->getExtraEntityNamespaces() as $namespace) {
                $this->schemaService->dropTable($namespace);
            }
            $pluginCodes[$packageName] = $pluginCode;
        }

        return $pluginCodes;
    }

    /**
     * composer remove を実行する前に, プラグインのアンインストール処理を済ませる.
     *
     * composer はパッケージのディレクトリを非同期の rm -rf で削除し, 同じバッチの削除がすべて始まってから完了を待つ.
     * ec-cube/plugin-installer の uninstall フックでアンインストール処理を行うと, 依存パッケージ (先に削除が始まる) の
     * ファイルを Doctrine のメタデータ読み込みで include する処理と rm -rf が競合し, 削除がときどき失敗する.
     * ここでアンインストールを済ませておけば, フックは登録の外れたプラグインを見つけられず何もしない.
     *
     * プラグインのファイルは残す. composer はインストール先のディレクトリが無いパッケージを未インストールとみなし,
     * 削除の処理を行わないため.
     *
     * 有効なプラグインや, 有効なプラグインから依存されているプラグインは対象外とし, フック側のエラーに任せる.
     * composer の管理外のプラグイン (アーカイブからインストールしたもの等) は composer remove で削除されないため触らない.
     *
     * @param array<string, string> $pluginCodes パッケージ名とプラグインコードの対応
     *
     * @return array{0: list<string>, 1: string} composer の管理下にあるプラグインコードと, その間の出力.
     *                                           $output を渡した場合, 出力は $output へ書き込み, 空文字を返す
     */
    private function uninstallPlugins(array $pluginCodes, ?OutputInterface $output): array
    {
        $managedCodes = [];
        // PluginManager が echo した内容をレスポンスへ混ぜないよう, runCommand() と同じくバッファに受ける
        ob_start();
        try {
            foreach ($pluginCodes as $packageName => $code) {
                // installed.php のパッケージ名は小文字
                $packageName = strtolower($packageName);
                if (!str_starts_with($packageName, 'ec-cube/') || !InstalledVersions::isInstalled($packageName)) {
                    continue;
                }
                $managedCodes[] = $code;

                $Plugin = null;
                foreach ($this->pluginRepository->findAll() as $p) {
                    // 大文字小文字を区別するファイルシステムを考慮して, dropTableToExtra() と同じく小文字で比較する
                    if (strtolower($p->getCode()) === strtolower($code)) {
                        $Plugin = $p;
                        break;
                    }
                }
                if ($Plugin === null || $Plugin->isEnabled()) {
                    continue;
                }
                $pluginService = ($this->pluginServiceClosure)();
                if ($pluginService->findDependentPlugin($Plugin->getCode(), true) !== []) {
                    continue;
                }
                // dropTableToExtra() のループで最後のプラグインに設定されたままなので, スキーマ更新で
                // SchemaService が除外する追加の Entity のネームスペースを, アンインストールするプラグインのものにする
                $this->pluginContext->setCode($code);
                $this->pluginContext->setUninstall();
                $pluginService->uninstall($Plugin, false);
            }
        } finally {
            // 例外で中断した場合や, この後に composer が失敗した場合も出力が残るよう, ここで書き出す
            $log = (string) ob_get_clean();
            if ($output !== null) {
                $output->write($log);
                $log = '';
            } elseif ($log !== '') {
                log_info($log);
            }
        }

        return [$managedCodes, $log];
    }
}
