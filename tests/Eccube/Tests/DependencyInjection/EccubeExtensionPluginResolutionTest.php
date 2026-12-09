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

namespace Eccube\Tests\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use Eccube\DependencyInjection\EccubeExtension;
use Eccube\DependencyInjection\Resource\PluginStateResource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\Filesystem\Filesystem;

/**
 * 有効なプラグインの判定 (EccubeExtension::configurePlugins()).
 *
 * 判定は doctrine.yaml の設定 (doctrine.dbal) から接続を作って dtb_plugin を読む.
 * 判定できなかった場合は, 全プラグイン無効としてコンパイルされたことが分かるよう理由を残す.
 */
final class EccubeExtensionPluginResolutionTest extends TestCase
{
    private const ENV_NAME = 'ECCUBE_TEST_PLUGIN_DATABASE_URL';

    private ?string $projectDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = sys_get_temp_dir().'/eccube_plugin_resolution_'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir([
            $this->projectDir.'/app/Plugin/Enabled',
            $this->projectDir.'/app/Plugin/Disabled',
        ]);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::ENV_NAME], $_ENV[self::ENV_NAME]);
        (new Filesystem())->remove((string) $this->projectDir);

        parent::tearDown();
    }

    /**
     * 実行時の Connection と同じく, doctrine.yaml の %env()% を解決して接続する.
     */
    public function testReadsEnabledPluginsThroughDoctrineConfig(): void
    {
        $_SERVER[self::ENV_NAME] = 'sqlite:///'.$this->createDatabase();

        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%']);

        $this->assertSame(['Enabled'], $container->getParameter('eccube.plugins.enabled'));
        $this->assertSame(['Disabled'], $container->getParameter('eccube.plugins.disabled'));
        $this->assertNull($container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER));
    }

    /**
     * dtb_plugin の状態をコンテナの鮮度判定に含める (PluginStateResource). 鮮度判定も同じ作り方で接続し,
     * 有効・無効が変わったらコンテナを作り直す.
     *
     * リソースはコンテナのメタファイルへ書き出されるため, 解決した接続先 (パスワード等) を持たない.
     */
    public function testRegistersPluginStateResourceWithoutResolvedConnectionParams(): void
    {
        $path = $this->createDatabase();
        $_SERVER[self::ENV_NAME] = 'sqlite:///'.$path;

        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%']);

        $resources = array_values(array_filter(
            $container->getResources(),
            static fn ($resource): bool => $resource instanceof PluginStateResource
        ));
        $this->assertCount(1, $resources);
        $this->assertTrue($resources[0]->isFresh(time()));

        $serialized = serialize($resources[0]);
        $this->assertStringNotContainsString($path, $serialized, '解決した接続先を書き出さない');
        $this->assertStringContainsString('%env('.self::ENV_NAME.')%', $serialized);

        (new \PDO('sqlite:'.$path))->exec("update dtb_plugin set enabled = 1 where code = 'Disabled'");
        $this->assertFalse(unserialize($serialized)->isFresh(time()), '有効・無効が変わったら作り直す');
    }

    /**
     * 環境変数の値に含まれる "%" (URL エンコードしたパスワード等) を, パラメータの記法として扱わない.
     */
    public function testKeepsPercentSignInEnvValue(): void
    {
        $path = $this->createDatabase('eccube%db.db');
        $_SERVER[self::ENV_NAME] = 'sqlite:///'.str_replace('%', '%25', $path);

        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%']);

        $this->assertSame(['Enabled'], $container->getParameter('eccube.plugins.enabled'));
    }

    /**
     * 接続先は DATABASE_URL ではなく doctrine.yaml の設定に従う.
     * URL を使わずに接続先を設定した環境でも, 実行時と同じ DB を読む.
     */
    public function testFollowsDoctrineConfigWithoutUrl(): void
    {
        $container = $this->configurePlugins(['driver' => 'pdo_sqlite', 'path' => $this->createDatabase()]);

        $this->assertSame(['Enabled'], $container->getParameter('eccube.plugins.enabled'));
        $this->assertNull($container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER));
    }

    /**
     * 接続できない場合は全プラグイン無効とし, 理由を残す (Kernel::boot() が警告をログへ出す).
     */
    public function testRecordsErrorWhenDatabaseIsUnreachable(): void
    {
        $_SERVER[self::ENV_NAME] = 'sqlite:///'.$this->projectDir.'/missing/dir/eccube.db';

        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%']);

        $this->assertSame([], $container->getParameter('eccube.plugins.enabled'));
        $this->assertSame(['Disabled', 'Enabled'], $container->getParameter('eccube.plugins.disabled'));
        $error = $container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER);
        $this->assertIsString($error);
        $this->assertStringContainsString('データベースへ接続できません', $error);
        $this->assertStringContainsString('Disabled, Enabled', $error, '無効として扱われるプラグインを示す');
        $this->assertStringContainsString('eccube:cache:build', $error);
    }

    /**
     * 設置済みのプラグインが無ければ, 判定できなくても失うものが無いため記録しない.
     */
    public function testDoesNotRecordErrorWithoutPlugins(): void
    {
        (new Filesystem())->remove([$this->projectDir.'/app/Plugin/Enabled', $this->projectDir.'/app/Plugin/Disabled']);
        $_SERVER[self::ENV_NAME] = 'sqlite:///'.$this->projectDir.'/missing/dir/eccube.db';

        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%']);

        $this->assertNull($container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER));
    }

    /**
     * DATABASE_URL が未設定 (インストール前や DB を要しない cache:warmup) は誤りではないため記録しない.
     */
    public function testIgnoresEmptyDatabaseUrl(): void
    {
        $container = $this->configurePlugins(['url' => '%env('.self::ENV_NAME.')%'], ['env('.self::ENV_NAME.')' => '']);

        $this->assertSame([], $container->getParameter('eccube.plugins.enabled'));
        $this->assertSame(['Disabled', 'Enabled'], $container->getParameter('eccube.plugins.disabled'));
        $this->assertNull($container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER));
    }

    /**
     * dtb_plugin が無いのはインストール前で, 全プラグイン無効が正しいため記録しない.
     */
    public function testIgnoresMissingPluginTable(): void
    {
        $path = $this->projectDir.'/empty.db';
        (new \PDO('sqlite:'.$path))->exec('create table dummy (id integer)');

        $container = $this->configurePlugins(['driver' => 'pdo_sqlite', 'path' => $path]);

        $this->assertSame([], $container->getParameter('eccube.plugins.enabled'));
        $this->assertNull($container->getParameter(EccubeExtension::PLUGIN_RESOLUTION_ERROR_PARAMETER));
    }

    private function createDatabase(string $fileName = 'eccube.db'): string
    {
        $path = $this->projectDir.'/'.$fileName;
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec('create table dtb_plugin (id integer primary key, code varchar(255), enabled boolean)');
        $pdo->exec("insert into dtb_plugin (code, enabled) values ('Enabled', 1), ('Disabled', 0)");

        return $path;
    }

    /**
     * @param array<string, mixed> $dbal
     * @param array<string, mixed> $parameters
     */
    private function configurePlugins(array $dbal, array $parameters = []): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag($parameters + [
            'kernel.project_dir' => $this->projectDir,
            'kernel.debug' => false,
            'kernel.environment' => 'test',
            'kernel.bundles' => [],
            'kernel.bundles_metadata' => [],
            'kernel.cache_dir' => $this->projectDir.'/var/cache',
            'kernel.build_dir' => $this->projectDir.'/var/build',
            'kernel.charset' => 'UTF-8',
            'kernel.container_class' => 'TestContainer',
        ]));
        $container->registerExtension(new DoctrineExtension());
        $container->loadFromExtension('doctrine', ['dbal' => $dbal + ['charset' => 'utf8']]);

        $extension = new class extends EccubeExtension {
            public function configure(ContainerBuilder $container): void
            {
                $this->configurePlugins($container);
            }
        };
        $extension->configure($container);

        return $container;
    }
}
