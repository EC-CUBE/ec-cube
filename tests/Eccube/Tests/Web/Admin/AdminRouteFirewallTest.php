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

namespace Eccube\Tests\Web\Admin;

use Eccube\Form\Validator\AdminRouteDir;
use Eccube\Tests\Web\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Routing\Router;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;

/**
 * 管理画面の URL (ECCUBE_ADMIN_ROUTE) が dev ファイアウォール (security: false) のパスと
 * 同じ名前でも, 管理画面に認証が掛かることを検査する.
 *
 * security.yaml の firewalls は上から順に照合されるため, admin が dev より前にある必要がある.
 *
 * @see https://github.com/EC-CUBE/ec-cube/issues/7366
 */
final class AdminRouteFirewallTest extends AbstractWebTestCase
{
    private const ENV_KEY = 'ECCUBE_ADMIN_ROUTE';

    private ?string $originalEnv = null;

    private ?string $originalServer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnv = $_ENV[self::ENV_KEY] ?? null;
        $this->originalServer = $_SERVER[self::ENV_KEY] ?? null;
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV_KEY], $_SERVER[self::ENV_KEY]);
        if (null !== $this->originalEnv) {
            $_ENV[self::ENV_KEY] = $this->originalEnv;
        }
        if (null !== $this->originalServer) {
            $_SERVER[self::ENV_KEY] = $this->originalServer;
        }

        parent::tearDown();
    }

    #[DataProvider(methodName: 'adminRouteParams')]
    public function testRedirectsToLoginWhenNotLoggedIn(string $adminRoute): void
    {
        $this->bootWithAdminRoute($adminRoute);

        $this->client->request(Request::METHOD_GET, '/'.$adminRoute.'/order');

        $response = $this->client->getResponse();
        $this->assertTrue(
            $response->isRedirect('http://localhost/'.$adminRoute.'/login'),
            sprintf('未ログインならログイン画面へリダイレクトする. Status=%d', $response->getStatusCode())
        );
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function adminRouteParams(): \Iterator
    {
        yield '初期値' => ['admin'];
        yield '_profiler' => ['_profiler'];
        yield '_wdt' => ['_wdt'];
        yield 'css' => ['css'];
        yield 'images' => ['images'];
        yield 'js' => ['js'];
    }

    /**
     * 管理画面の URL が初期値のとき, プロファイラ等には従来どおり認証が掛からないこと.
     */
    #[DataProvider(methodName: 'devPathParams')]
    public function testDevFirewallIsStillUsedWithDefaultAdminRoute(string $path): void
    {
        $this->bootWithAdminRoute('admin');

        /** @var FirewallMap $firewallMap */
        $firewallMap = static::getContainer()->get('security.firewall.map');
        $config = $firewallMap->getFirewallConfig(Request::create($path));

        $this->assertInstanceOf(FirewallConfig::class, $config);
        $this->assertSame('dev', $config->getName());
        $this->assertFalse($config->isSecurityEnabled());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function devPathParams(): \Iterator
    {
        yield '_profiler' => ['/_profiler/abcdef'];
        yield '_wdt' => ['/_wdt/abcdef'];
        yield 'css' => ['/css/style.css'];
        yield 'images' => ['/images/logo.png'];
        yield 'js' => ['/js/app.js'];
    }

    /**
     * すでに dev ファイアウォールと同じ名前で運用しているサイトでは, 現在の名前のまま保存でき, 同種のほかの名前へは変更できないこと.
     *
     * 現在の名前も拒否すると, URL を変えない限りセキュリティ管理を保存できなくなる.
     */
    public function testAcceptsOnlyCurrentAdminRouteAmongDevPaths(): void
    {
        $this->bootWithAdminRoute('images');
        $validator = static::getContainer()->get('validator');

        $this->assertCount(0, $validator->validate('images', new AdminRouteDir()));

        foreach (['_profiler', '_wdt', 'css', 'js'] as $name) {
            $violations = $validator->validate($name, new AdminRouteDir());
            $this->assertCount(1, $violations, $name);
            $this->assertSame('form_error.admin_route_dir_unsecured', $violations[0]->getMessageTemplate());
        }
    }

    /**
     * 管理画面の URL を差し替えてカーネルを起動し直す.
     */
    private function bootWithAdminRoute(string $adminRoute): void
    {
        // EnvVarProcessor は $_ENV を $_SERVER より優先するため, 両方を差し替える
        $_ENV[self::ENV_KEY] = $_SERVER[self::ENV_KEY] = $adminRoute;

        static::ensureKernelShutdown();
        $this->client = static::createClient();

        // ルーティングのキャッシュには元の管理画面の URL が埋め込まれている.
        // 読み書きのどちらも行わないようにし, ほかのテストが使うキャッシュにも影響させない
        $router = static::getContainer()->get('router');
        $this->assertInstanceOf(Router::class, $router);
        $router->setOption('cache_dir', null);
    }
}
