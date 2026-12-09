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

namespace Eccube\Tests\EventListener;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\Member;
use Eccube\EventListener\TwoFactorAuthListener;
use Eccube\Request\Context;
use Eccube\Service\TwoFactorAuthService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TwoFactorAuthListenerTest extends TestCase
{
    /**
     * MCP のエンドポイントをステートレスな firewall（API プラグインの Bearer トークン認証）で受けた場合は、
     * 2段階認証の Cookie を送らないため、2段階認証の画面へリダイレクトしない。
     */
    #[DataProvider(methodName: 'mcpPathProvider')]
    public function testStatelessMcpEndpointIsNotRedirected(string $path): void
    {
        $twoFactorAuthService = $this->createTwoFactorAuthService();
        $twoFactorAuthService->expects($this->never())->method('saveTargetPath');

        $controller = fn () => new Response('mcp');
        $event = $this->createEvent($controller, $path);

        $this->createListener($twoFactorAuthService, self::statelessFirewall())
            ->onKernelController($event);

        $this->assertSame($controller, $event->getController());
    }

    public static function mcpPathProvider(): \Iterator
    {
        yield 'endpoint' => ['/admin/mcp'];
        yield 'below endpoint' => ['/admin/mcp/foo'];
    }

    /**
     * 次の場合は除外せず、従来どおり 2段階認証の画面へリダイレクトする。
     * - セッションで認証する firewall（管理画面）。MCP のエンドポイントへ来た場合も含む
     * - firewall の設定が取れない場合
     * - MCP 以外のパスへのステートレスな認証（プラグインが追加する Basic 認証等）
     * - MCP のパスと接頭辞だけが一致するパス
     */
    #[DataProvider(methodName: 'redirectedProvider')]
    public function testRedirected(?FirewallConfig $firewallConfig, string $path): void
    {
        $twoFactorAuthService = $this->createTwoFactorAuthService();
        $twoFactorAuthService->expects($this->once())->method('saveTargetPath');

        $controller = fn () => new Response('admin');
        $event = $this->createEvent($controller, $path);

        $this->createListener($twoFactorAuthService, $firewallConfig)
            ->onKernelController($event);

        $this->assertNotSame($controller, $event->getController());
        $response = ($event->getController())();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/admin/two_factor_auth', $response->getTargetUrl());
    }

    public static function redirectedProvider(): \Iterator
    {
        $admin = new FirewallConfig('admin', 'security.user_checker');

        yield 'admin firewall' => [$admin, '/admin/order'];
        yield 'admin firewall on mcp endpoint' => [$admin, '/admin/mcp'];
        yield 'no firewall config' => [null, '/admin/order'];
        yield 'no firewall config on mcp endpoint' => [null, '/admin/mcp'];
        yield 'stateless firewall outside mcp' => [self::statelessFirewall(), '/admin/order'];
        yield 'stateless firewall on mcp prefix only' => [self::statelessFirewall(), '/admin/mcpfoo'];
    }

    private static function statelessFirewall(): FirewallConfig
    {
        return new FirewallConfig('mcp', 'security.user_checker', stateless: true);
    }

    private function createTwoFactorAuthService(): TwoFactorAuthService&MockObject
    {
        $twoFactorAuthService = $this->createMock(TwoFactorAuthService::class);
        $twoFactorAuthService->method('isEnabled')->willReturn(true);
        $twoFactorAuthService->method('isAuth')->willReturn(false);

        return $twoFactorAuthService;
    }

    private function createListener(TwoFactorAuthService $twoFactorAuthService, ?FirewallConfig $firewallConfig): TwoFactorAuthListener
    {
        $Member = (new Member())
            ->setTwoFactorAuthEnabled(true)
            ->setTwoFactorAuthKey('JBSWY3DPEHPK3PXP');

        $context = $this->createStub(Context::class);
        $context->method('isAdmin')->willReturn(true);
        $context->method('getCurrentUser')->willReturn($Member);

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnMap([
            ['admin_two_factor_auth', [], UrlGeneratorInterface::ABSOLUTE_PATH, '/admin/two_factor_auth'],
        ]);

        $security = $this->createStub(Security::class);
        $security->method('getFirewallConfig')->willReturn($firewallConfig);

        $eccubeConfig = $this->createStub(EccubeConfig::class);
        $eccubeConfig->method('get')->willReturnMap([['eccube_admin_route', 'admin']]);

        return new TwoFactorAuthListener(
            $eccubeConfig,
            $context,
            $router,
            $twoFactorAuthService,
            $security,
        );
    }

    private function createEvent(callable $controller, string $path): ControllerArgumentsEvent
    {
        $request = Request::create($path);
        $request->attributes->set('_route', 'dummy_route');

        return new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            [],
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
