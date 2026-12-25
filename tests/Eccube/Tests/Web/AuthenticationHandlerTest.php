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

namespace Eccube\Tests\Web;

use Eccube\Entity\Customer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AuthenticationHandlerTest extends AbstractWebTestCase
{
    private ?Customer $Customer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->Customer = $this->createCustomer();
    }

    public function testAuthenticationSuccessHandler()
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping'),
            '_failure_path' => $this->generateUrl('shopping_login'),
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'password',
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping', [], UrlGeneratorInterface::ABSOLUTE_PATH)));
    }

    public function testAuthenticationFailureHandler()
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping'),
            '_failure_path' => $this->generateUrl('shopping_login'),
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'foo',
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('shopping_login', [], UrlGeneratorInterface::ABSOLUTE_PATH)));
    }

    public function testAuthenticationSuccessHandlerKeepsQueryString(): void
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping', ['foo' => 'bar', 'baz' => 'qux']).'#frag',
            '_failure_path' => $this->generateUrl('shopping_login'),
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'password',
        ]);

        $this->assertSame(
            $this->generateUrl('shopping', ['foo' => 'bar', 'baz' => 'qux'], UrlGeneratorInterface::ABSOLUTE_PATH).'#frag',
            $this->client->getResponse()->headers->get('Location'),
            'ログイン後の遷移先でクエリ文字列と # 以降を保持する'
        );
    }

    public function testAuthenticationFailureHandlerKeepsQueryString(): void
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping'),
            '_failure_path' => $this->generateUrl('shopping_login', ['foo' => 'bar']).'#frag',
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'foo',
        ]);

        $this->assertSame(
            $this->generateUrl('shopping_login', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH).'#frag',
            $this->client->getResponse()->headers->get('Location'),
            'ログイン失敗時の遷移先でクエリ文字列と # 以降を保持する'
        );
    }

    public function testAuthenticationSuccessHandlerWithInvalidPath()
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => 'http://example.com/bar?x=1#f',
            '_failure_path' => $this->generateUrl('shopping_login'),
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'password',
        ]);

        // 外部 URL は前段の HttpUtils が / に置き換えるため、クエリ文字列と # 以降も付け直さない
        $this->assertSame(
            $this->generateUrl('homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            $this->client->getResponse()->headers->get('Location'),
            'アプリケーション外部のURLが指定された場合は homepage へリダイレクトする'
        );
    }

    public function testAuthenticationFailureHandlerWithInvalidPath()
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping'),
            '_failure_path' => 'http://example.com/baz?x=1#f',
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'quux',
        ]);

        // 外部 URL は前段の HttpUtils が / に置き換えるため、クエリ文字列と # 以降も付け直さない
        $this->assertSame(
            $this->generateUrl('homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            $this->client->getResponse()->headers->get('Location'),
            'アプリケーション外部のURLが指定された場合は homepage へリダイレクトする'
        );
    }

    /**
     * ブラウザが別ホストの URL として解釈するパス.
     *
     * @return iterable<string, array{string}>
     */
    public static function schemeRelativePathProvider(): iterable
    {
        yield 'スラッシュ 2 つで始まる' => ['//example.com/bar'];
        yield 'スラッシュとバックスラッシュで始まる' => ['/\\example.com/bar'];
        yield '自ホストの URL でパスがスラッシュ 2 つで始まる' => ['http://localhost//example.com/bar'];
        yield 'クエリ文字列と # 以降が付いている' => ['//example.com/bar?x=1#f'];
    }

    #[DataProvider(methodName: 'schemeRelativePathProvider')]
    public function testAuthenticationSuccessHandlerWithSchemeRelativePath(string $path): void
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $path,
            '_failure_path' => $this->generateUrl('shopping_login'),
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'password',
        ]);

        $this->assertSame(
            $this->generateUrl('homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            $this->client->getResponse()->headers->get('Location'),
            '別ホストの URL として解釈されるパスが指定された場合は homepage へリダイレクトする'
        );
    }

    #[DataProvider(methodName: 'schemeRelativePathProvider')]
    public function testAuthenticationFailureHandlerWithSchemeRelativePath(string $path): void
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('mypage_login'), [
            '_csrf_token' => 'dummy',
            '_target_path' => $this->generateUrl('shopping'),
            '_failure_path' => $path,
            'login_email' => $this->Customer->getEmail(),
            'login_pass' => 'quux',
        ]);

        $this->assertSame(
            $this->generateUrl('homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            $this->client->getResponse()->headers->get('Location'),
            '別ホストの URL として解釈されるパスが指定された場合は homepage へリダイレクトする'
        );
    }
}
