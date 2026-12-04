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

use Eccube\Tests\Web\AbstractWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class LoginControllerTest extends AbstractWebTestCase
{
    public function testRoutingAdminLogin()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_login'));

        // ログイン
        $this->assertSame(
            Response::HTTP_OK,
            $this->client->getResponse()->getStatusCode(),
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testRoutingAdminLoginCheck()
    {
        // see https://stackoverflow.com/a/38661340/4956633
        $this->client->request(
            Request::METHOD_POST, $this->generateUrl('admin_login'),
            [
                'login_id' => 'admin',
                'password' => 'password',
                '_csrf_token' => 'dummy',
            ]
        );

        $this->assertNotNull(static::getContainer()->get(TokenStorageInterface::class)->getToken(), 'ログインしているかどうか');
    }

    /**
     * 管理画面: 未ログインでクエリ文字列付きの URL を開くと、ログイン後にクエリ文字列付きの URL へ戻る
     *
     * OAuth の認可リクエスト（/admin/authorize?response_type=code&...）で必要になる（#7329）
     */
    public function testRedirectToTargetPathWithQueryStringAfterLogin(): void
    {
        // 遷移先は Request::getUri() で保存され、クエリはキー順に正規化される
        $query = ['foo' => 'bar', 'page_count' => '50'];
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_order', $query));
        $this->assertTrue($this->client->getResponse()->isRedirect(), '未ログインならログイン画面へリダイレクトする');

        $this->client->request(
            Request::METHOD_POST, $this->generateUrl('admin_login'),
            [
                'login_id' => 'admin',
                'password' => 'password',
                '_csrf_token' => 'dummy',
            ]
        );

        $this->assertSame(
            $this->generateUrl('admin_order', $query, UrlGeneratorInterface::ABSOLUTE_PATH),
            $this->client->getResponse()->headers->get('Location')
        );
    }

    /**
     * 管理画面: 未ログイン時は 302 でログイン画面にリダイレクトされる
     */
    public function testRoutingAdminLoginNotLoggedInReturns302()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_homepage'));

        // ログイン
        $this->assertSame(
            Response::HTTP_FOUND,
            $this->client->getResponse()->getStatusCode(),
            (string) $this->client->getResponse()->getContent()
        );
    }
}
