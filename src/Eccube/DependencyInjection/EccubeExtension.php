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

namespace Eccube\DependencyInjection;

use Doctrine\DBAL\Connection;
use Eccube\DependencyInjection\Resource\PluginStateResource;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\Finder\Finder;

class EccubeExtension extends Extension implements PrependExtensionInterface
{
    /**
     * プラグインのテンプレートを上書きするディレクトリ (kernel.project_dir からの相対パス).
     *
     * configureTwigPaths() が [code] を @PluginCode へ登録する. 登録先を読む側
     * (PageContentService) も同じ値から組み立て, 書き出したファイルが登録されたパスとずれないようにする.
     * eccube_theme_app_dir はテーマの配置先の設定で, プラグインの上書き先は従来どおりこの値で固定する.
     */
    public const PLUGIN_TEMPLATE_OVERRIDE_DIR = 'app/template/plugin';

    /**
     * 有効なプラグインを判定できなかった理由を持つパラメータ (判定できた場合は null).
     *
     * @see EccubeExtension::reportPluginResolutionError()
     */
    public const PLUGIN_RESOLUTION_ERROR_PARAMETER = 'eccube.plugins.resolution_error';

    /**
     * Loads a specific configuration.
     *
     * @param array<mixed> $configs
     *
     * @throws \InvalidArgumentException When provided tag is not defined in this extension
     */
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $this->processConfiguration($configuration, $configs);
    }

    #[\Override]
    public function getAlias(): string
    {
        return 'eccube';
    }

    /**
     * @param array<mixed> $config
     */
    #[\Override]
    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return parent::getConfiguration($config, $container);
    }

    /**
     * Allow an extension to prepend the extension configurations.
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        // FrameworkBundleの設定を動的に変更する.
        $this->configureFramework($container);

        // プラグインの有効無効判定および初期化を行う.
        $this->configurePlugins($container);
    }

    protected function configureFramework(ContainerBuilder $container): void
    {
        $forceSSL = $container->resolveEnvPlaceholders('%env(ECCUBE_FORCE_SSL)%', true);
        // envから取得した内容が文字列のため, booleanに変換
        if ('1' === $forceSSL) {
            $forceSSL = true;
        } elseif ('0' === $forceSSL) {
            $forceSSL = false;
        }

        // SSL強制時は, httpsのみにアクセス制限する
        $accessControl = [
            ['path' => '^/%eccube_admin_route%/login', 'roles' => 'IS_AUTHENTICATED_ANONYMOUSLY'],
            ['path' => '^/%eccube_admin_route%/', 'roles' => 'ROLE_ADMIN'],
            ['path' => '^/mypage/login', 'roles' => 'IS_AUTHENTICATED_ANONYMOUSLY'],
            ['path' => '^/mypage/withdraw_complete', 'roles' => 'IS_AUTHENTICATED_ANONYMOUSLY'],
            ['path' => '^/mypage/change', 'roles' => 'IS_AUTHENTICATED_FULLY'],
            ['path' => '^/mypage/', 'roles' => 'ROLE_USER'],
        ];
        if ($forceSSL) {
            foreach ($accessControl as &$control) {
                $control['requires_channel'] = 'https';
            }
        }

        // security.ymlでは制御できないため, ここで定義する.
        $container->prependExtensionConfig('security', [
            'access_control' => $accessControl,
        ]);

        $configs = $container->getExtensionConfig('eccube');
        $configs = array_reverse($configs);
        $rateLimiterConfigs = [];

        foreach ($configs as $config) {
            if (empty($config['rate_limiter'])) {
                continue;
            }
            foreach ($config['rate_limiter'] as $id => $limiter) {
                $container->prependExtensionConfig('framework', [
                    'rate_limiter' => [
                        $id => [
                            'policy' => 'fixed_window',
                            'limit' => $limiter['limit'],
                            'interval' => $limiter['interval'],
                            'cache_pool' => 'rate_limiter.cache',
                        ],
                    ],
                ]);
                // Customize > Plugin > 本体
                if (isset($limiter['route']) && !isset($rateLimiterConfigs[$limiter['route']][$id])) {
                    $processor = new Processor();
                    $configuration = new Configuration();
                    $processed = $processor->processConfiguration($configuration, ['eccube' => ['rate_limiter' => [$id => $limiter]]]);
                    $rateLimiterConfigs[$limiter['route']][$id] = $processed['rate_limiter']['limiters'][$id];
                }
            }
        }

        $container->setParameter('eccube_rate_limiter_configs', $rateLimiterConfigs);
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    protected function configurePlugins(ContainerBuilder $container): void
    {
        $pluginDir = $container->getParameter('kernel.project_dir').'/app/Plugin';
        $pluginDirs = $this->getPluginDirectories($pluginDir);

        $container->setParameter('eccube.plugins.enabled', []);
        // ファイル設置のみの場合は, 無効なプラグインとみなす.
        // DB接続後, 有効無効の判定を行う.
        $container->setParameter('eccube.plugins.disabled', $pluginDirs);
        $container->setParameter(self::PLUGIN_RESOLUTION_ERROR_PARAMETER, null);

        // prependのタイミングではコンテナのインスタンスは利用できないため,
        // doctrine.yaml の設定から, 実行時の Connection と同じ引数で接続を作る (PluginDatabaseConnection 参照).
        try {
            $connection = PluginDatabaseConnection::fromContainer($container);
            $conn = $connection?->connect();
        } catch (\Throwable $e) {
            // 環境変数の処理 (key: 等) の例外文には環境変数の値がそのまま入ることがある.
            // 理由はコンテナとログに残るため, 例外クラスだけを残す
            $this->reportPluginResolutionError($container, $pluginDirs, sprintf('データベースの接続設定を読めません (%s)', $e::class));

            return;
        }

        if (null === $connection || null === $conn) {
            // DATABASE_URL 未設定 (インストール前や DB を要しない cache:warmup 等) では
            // 有効プラグインを判定できない. ファイル設置のみ = 全プラグイン無効とする (従来の挙動を踏襲).
            // 接続先を設定していない状態は誤りではないため記録しない (インストール画面の操作のたびに警告が出る).
            return;
        }

        try {
            $conn->executeQuery('select 1');
        } catch (\Throwable $e) {
            $conn->close();
            $this->reportPluginResolutionError($container, $pluginDirs, sprintf('データベースへ接続できません (%s)', $this->describeConnectionError($e)));

            return;
        }

        try {
            // dtb_plugin が無いのはインストール前で, 全プラグイン無効が正しい
            if (!$this->isConnected($conn)) {
                return;
            }

            $plugins = $conn->executeQuery('select * from dtb_plugin')->fetchAllAssociative();
        } catch (\Throwable $e) {
            // 権限が無い等. 接続と同じく, 判定できなかったことを残してコンパイルは続ける
            $this->reportPluginResolutionError($container, $pluginDirs, sprintf('dtb_plugin を読めません (%s)', $this->describeConnectionError($e)));

            return;
        } finally {
            $conn->close();
        }

        // dtb_plugin の内容をコンテナの鮮度判定に含める.
        // これが無いと、プラグインを有効化・無効化してもコンテナが作り直されず、
        // 下で決める eccube.plugins.enabled が DB と食い違ったまま使われる.
        // 鮮度の判定でも同じ作り方で接続する (判定と別の DB を読むと, 起動のたびに作り直しになる)
        $container->addResource(new PluginStateResource(PluginStateResource::toState($plugins), $connection));

        $enabled = [];
        foreach ($plugins as $plugin) {
            if (array_key_exists('enabled', $plugin) && $plugin['enabled']) {
                $enabled[] = $plugin['code'];
            }
        }

        $disabled = [];
        foreach ($pluginDirs as $dir) {
            if (!in_array($dir, $enabled)) {
                $disabled[] = $dir;
            }
        }

        // 他で使いまわすため, パラメータで保持しておく.
        $container->setParameter('eccube.plugins.enabled', $enabled);
        $container->setParameter('eccube.plugins.disabled', $disabled);

        $pluginDir = $container->getParameter('kernel.project_dir').'/app/Plugin';
        $this->configureTwigPaths($container, $enabled, $pluginDir);
        $this->configureTranslations($container, $enabled, $pluginDir);
    }

    /**
     * 有効なプラグインを判定できなかったことを記録する.
     *
     * 判定できない場合は全プラグイン無効としてコンテナがコンパイルされ, 作り直すまでその状態が続く.
     * dtb_plugin では有効なのに画面では無効になるため, Kernel::boot() で警告をログへ出せるよう
     * パラメータへ残す. 設置済みのプラグインが無ければ失うものが無いため記録しない.
     *
     * @param list<string> $pluginDirs
     */
    private function reportPluginResolutionError(ContainerBuilder $container, array $pluginDirs, string $reason): void
    {
        if ([] === $pluginDirs) {
            return;
        }

        $message = sprintf(
            '%s のため, 有効なプラグインを判定できませんでした. 設置済みのプラグイン (%s) はすべて無効として扱われます.'
            .' データベースへ接続できる状態で bin/console eccube:cache:build を実行し, コンテナを作り直してください.',
            $reason,
            implode(', ', $pluginDirs)
        );

        // 理由に "%" が含まれると, コンパイル中にパラメータの参照として解決され例外になる.
        // コンパイルの最後に戻されるため, Kernel::boot() には元の文字列が渡る
        $container->setParameter(self::PLUGIN_RESOLUTION_ERROR_PARAMETER, $container->getParameterBag()->escapeValue($message));
    }

    /**
     * 接続・問い合わせの失敗をログへ残せる形にする.
     *
     * DB の原因 (接続拒否, 認証失敗等) は調べるのに要るため残すが, URL 形式の認証情報は伏せ, 長さを切る.
     */
    private function describeConnectionError(\Throwable $e): string
    {
        $message = preg_replace('#([a-z][a-z0-9+.-]*://)[^/@\s]*@#i', '$1***@', $e->getMessage()) ?? '';

        return sprintf('%s: %s', $e::class, mb_strimwidth($message, 0, 300, '...'));
    }

    /**
     * @param string[] $enabled
     */
    protected function configureTwigPaths(ContainerBuilder $container, array $enabled, string $pluginDir): void
    {
        $paths = [];
        $projectDir = $container->getParameter('kernel.project_dir');

        foreach ($enabled as $code) {
            // app/template/plugin/[plugin code]
            $dir = $projectDir.'/'.self::PLUGIN_TEMPLATE_OVERRIDE_DIR.'/'.$code;
            if (file_exists($dir)) {
                $paths[$dir] = $code;
            }
            // app/Plugin/[plugin code]/Resource/template
            $dir = $pluginDir.'/'.$code.'/Resource/template';
            if (file_exists($dir)) {
                $paths[$dir] = $code;
            }
        }

        if (!empty($paths)) {
            $container->prependExtensionConfig('twig', [
                'paths' => $paths,
            ]);
        }
    }

    /**
     * @param string[] $enabled
     */
    protected function configureTranslations(ContainerBuilder $container, array $enabled, string $pluginDir): void
    {
        $paths = [];

        foreach ($enabled as $code) {
            $dir = $pluginDir.'/'.$code.'/Resource/locale';
            if (file_exists($dir)) {
                $paths[] = $dir;
            }
        }

        if (!empty($paths)) {
            $container->prependExtensionConfig('framework', [
                'translator' => [
                    'paths' => $paths,
                ],
            ]);
        }
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    protected function isConnected(Connection $conn): bool
    {
        try {
            $conn->executeQuery('select 1');
        } catch (\Exception) {
            return false;
        }

        $tableNames = $conn->createSchemaManager()->listTableNames();

        return in_array('dtb_plugin', $tableNames);
    }

    /**
     * @return array<int, string>
     */
    protected function getPluginDirectories(string $pluginDir): array
    {
        $finder = (new Finder())
            ->in($pluginDir)
            ->sortByName()
            ->depth(0)
            ->directories();

        $dirs = [];
        foreach ($finder as $dir) {
            $dirs[] = $dir->getBaseName();
        }

        return $dirs;
    }
}
