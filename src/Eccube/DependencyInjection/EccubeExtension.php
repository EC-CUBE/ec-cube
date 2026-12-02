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

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use Doctrine\DBAL\Connection;
use Eccube\DependencyInjection\Resource\PluginStateResource;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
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
        // doctrine.yaml の設定から, 実行時の Connection と同じ引数で接続を作る (createPluginConnection() 参照).
        try {
            $conn = $this->createPluginConnection($container);
        } catch (\Throwable $e) {
            $this->reportPluginResolutionError($container, $pluginDirs, sprintf('データベースの接続設定を読めません (%s: %s)', $e::class, $e->getMessage()));

            return;
        }

        if (null === $conn) {
            // DATABASE_URL 未設定 (インストール前や DB を要しない cache:warmup 等) では
            // 有効プラグインを判定できない. ファイル設置のみ = 全プラグイン無効とする (従来の挙動を踏襲).
            // 接続先を設定していない状態は誤りではないため記録しない (インストール画面の操作のたびに警告が出る).
            return;
        }

        try {
            $conn->executeQuery('select 1');
        } catch (\Throwable $e) {
            $this->reportPluginResolutionError($container, $pluginDirs, sprintf('データベースへ接続できません (%s: %s)', $e::class, $e->getMessage()));

            return;
        }

        // dtb_plugin が無いのはインストール前で, 全プラグイン無効が正しい
        if (!$this->isConnected($conn)) {
            return;
        }

        $stmt = $conn->executeQuery('select * from dtb_plugin');
        $plugins = $stmt->fetchAllAssociative();
        $conn->close();

        // dtb_plugin の内容をコンテナの鮮度判定に含める.
        // これが無いと、プラグインを有効化・無効化してもコンテナが作り直されず、
        // 下で決める eccube.plugins.enabled が DB と食い違ったまま使われる.
        $container->addResource(new PluginStateResource(PluginStateResource::toState($plugins)));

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
     * 有効なプラグインの判定に使う接続を, doctrine.yaml の設定 (doctrine.dbal) から作る.
     *
     * 判定はコンテナのコンパイル中 (prepend) に行うため, doctrine.dbal.default_connection のサービスは使えない.
     * 代わりに, 判定専用の ContainerBuilder で DoctrineExtension を読み込み, 実行時の Connection に渡る引数
     * (URL の解析・ドライバ・server_version・charset・ドライバオプション等) をそのまま使う.
     * DATABASE_URL を直接読んで接続を組み立てると, doctrine.yaml の設定や DBAL の URL の扱いとずれ,
     * 実行時には接続できる DB を判定時だけ読めず「全プラグインが無効」と固定されることがある.
     *
     * DATABASE_URL が未設定 (空) の場合は null を返す.
     *
     * @throws \Throwable 設定を読めない場合
     */
    private function createPluginConnection(ContainerBuilder $container): ?Connection
    {
        $configs = array_values(array_filter(array_map(
            static fn (array $config): array => array_intersect_key($config, ['dbal' => true]),
            $container->getExtensionConfig('doctrine')
        )));
        if ([] === $configs) {
            return null;
        }

        $builder = new ContainerBuilder(new EnvPlaceholderParameterBag($container->getParameterBag()->all()));
        $configs = $builder->getParameterBag()->resolveValue($configs);
        (new DoctrineExtension())->load($configs, $builder);

        $connectionName = $builder->getParameter('doctrine.default_connection');
        $definition = $builder->getDefinition(sprintf('doctrine.dbal.%s_connection', $connectionName));
        /** @var array<string, mixed> $params */
        $params = $builder->resolveEnvPlaceholders($definition->getArgument(0), true);
        /** @var array<string, string> $mappingTypes */
        $mappingTypes = $builder->resolveEnvPlaceholders($definition->getArgument(3), true);

        if (array_key_exists('url', $params) && '' === (string) $params['url']) {
            return null;
        }

        return (new ConnectionFactory())->createConnection($params, null, null, $mappingTypes);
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

        $container->setParameter(self::PLUGIN_RESOLUTION_ERROR_PARAMETER, sprintf(
            '%s のため, 有効なプラグインを判定できませんでした. 設置済みのプラグイン (%s) はすべて無効として扱われます.'
            .' データベースへ接続できる状態で bin/console eccube:cache:build を実行し, コンテナを作り直してください.',
            $reason,
            implode(', ', $pluginDirs)
        ));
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
