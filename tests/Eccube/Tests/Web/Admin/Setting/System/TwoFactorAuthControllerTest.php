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

namespace Eccube\Tests\Web\Admin\Setting\System;

use Eccube\Entity\AuthorityRole;
use Eccube\Entity\Member;
use Eccube\Repository\MemberRepository;
use Eccube\Service\TwoFactorAuthService;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RobThree\Auth\Providers\Qr\QRServerProvider;
use RobThree\Auth\TwoFactorAuth;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TwoFactorAuthControllerTest extends AbstractAdminWebTestCase
{
    protected ?MemberRepository $memberRepository = null;

    protected ?TwoFactorAuthService $twoFactorAuthService = null;

    protected ?TwoFactorAuth $tfa = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberRepository = $this->entityManager->getRepository(Member::class);
        $this->twoFactorAuthService = static::getContainer()->get(TwoFactorAuthService::class);
        $this->tfa = new TwoFactorAuth(new QRServerProvider());
    }

    /**
     * 正常系1: 2FA有効済み・登録済みユーザーの認証成功
     * 管理画面 → ログイン → 2FA認証 → ログイン成功
     */
    public function testAuthSuccessWithRegisteredUser()
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 2FA設定済みの新規メンバーを作成
        $authKey = $this->twoFactorAuthService->createSecret();
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($authKey);
        $this->entityManager->persist($Member);
        $this->entityManager->flush();

        // 新しいMemberでログイン
        $this->loginTo($Member);

        // 2FA認証画面にアクセス（CSRFトークン取得のため）
        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        // CSRFトークンを取得
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');

        // 正しいTOTPコードを生成して送信
        $validCode = $this->tfa->getCode($authKey);
        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth'), [
            'admin_two_factor_auth' => [
                'device_token' => $validCode,
                '_token' => $token,
            ],
        ]);

        // ホームにリダイレクトされることを確認（ログイン成功）
        $this->assertTrue(
            $this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')),
            '2FA認証成功後、ホームにリダイレクトされるべき'
        );
    }

    /**
     * 2FA認証の前に開こうとした管理画面の URL へ、クエリ文字列付きで戻る（#7331）
     */
    public function testAuthRedirectsToTargetPathWithQueryString(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createRegisteredMemberAndLogin();

        // 遷移先は Request::getRequestUri() で保存されるため、クエリ文字列は送った順のまま
        $targetPath = $this->generateUrl('admin_order', ['page_count' => '50', 'foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->client->request(Request::METHOD_GET, $targetPath);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_two_factor_auth')));

        $this->submitAuthCode($Member);

        $this->assertSame($targetPath, $this->client->getResponse()->headers->get('Location'));
        $this->assertFalse(
            $this->client->getRequest()->getSession()->has(TwoFactorAuthService::TARGET_PATH_SESSION_KEY),
            '使った遷移先はセッションから消す'
        );
    }

    /**
     * 未ログインで開いた管理画面の URL へ、ログインと2FA認証を経て戻る（#7331）
     *
     * フォームログインの成功ハンドラーが元の URL へ戻し、その要求をリスナーが保存する経路を通す
     */
    public function testRedirectsToTargetPathAfterLoginAndAuth(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($this->twoFactorAuthService->createSecret());
        $this->entityManager->persist($Member);
        $this->entityManager->flush();

        // setUp() でログインしたセッションを捨て、未ログインの状態から始める
        $this->client->getCookieJar()->clear();

        $targetPath = $this->generateUrl('admin_order', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->client->request(Request::METHOD_GET, $targetPath);
        $this->assertStringEndsWith(
            $this->generateUrl('admin_login', [], UrlGeneratorInterface::ABSOLUTE_PATH),
            (string) $this->client->getResponse()->headers->get('Location'),
            '未ログインならログイン画面へリダイレクトする'
        );

        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_login'), [
            'login_id' => $Member->getLoginId(),
            'password' => 'password',
            '_csrf_token' => 'dummy',
        ]);
        $this->assertSame($targetPath, $this->client->getResponse()->headers->get('Location'), 'ログイン後はクエリ文字列を含めて元の URL へ戻る');

        $this->client->request(Request::METHOD_GET, $targetPath);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_two_factor_auth')));

        $this->submitAuthCode($Member);

        $this->assertSame($targetPath, $this->client->getResponse()->headers->get('Location'), '2FA認証の後もクエリ文字列を含めて元の URL へ戻る');
    }

    /**
     * 2FAの初回設定の前に開こうとした管理画面の URL へ戻る（#7331）
     */
    public function testSetupRedirectsToTargetPath(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey(null);
        $this->entityManager->persist($Member);
        $this->entityManager->flush();
        $this->loginTo($Member);

        $targetPath = $this->generateUrl('admin_order', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->client->request(Request::METHOD_GET, $targetPath);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_two_factor_auth_set')));

        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth_set'));
        $authKey = $crawler->filter('input[name="admin_two_factor_auth[auth_key]"]')->attr('value');
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');
        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth_set'), [
            'admin_two_factor_auth' => [
                'device_token' => $this->tfa->getCode($authKey),
                'auth_key' => $authKey,
                '_token' => $token,
            ],
        ]);

        $this->assertSame($targetPath, $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * POST・XHR のリクエストは遷移先として保存せず、2FA認証の後は管理画面トップへ戻る
     *
     * @param array<string, string> $server
     */
    #[DataProvider(methodName: 'notSavedRequestProvider')]
    public function testAuthDoesNotSaveTargetPathForPostOrXhr(string $method, array $server): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createRegisteredMemberAndLogin();

        $this->client->request($method, $this->generateUrl('admin_order', ['foo' => 'bar']), [], [], $server);
        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_two_factor_auth')));

        $this->submitAuthCode($Member);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')));
    }

    /**
     * @return \Iterator<string, array{string, array<string, string>}>
     */
    public static function notSavedRequestProvider(): \Iterator
    {
        yield 'POST' => [Request::METHOD_POST, []];
        yield 'XHR' => [Request::METHOD_GET, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']];
    }

    /**
     * セッションに保存した遷移先を使う（下の不正値のテストが、保存の仕組みを正しく使えていることの確認）
     */
    public function testAuthUsesSavedTargetPath(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createRegisteredMemberAndLogin();
        $targetPath = $this->generateUrl('admin_order', [], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->saveTargetPath($Member->getId(), $targetPath);

        $this->submitAuthCode($Member);

        $this->assertSame($targetPath, $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * 保存された遷移先が管理画面配下のパスでなければ、管理画面トップへ戻る
     */
    #[DataProvider(methodName: 'invalidTargetPathProvider')]
    public function testAuthIgnoresInvalidTargetPath(string $targetPath): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 危険文字の検査を確かめるケースは、接頭辞の検査だけで弾かれないよう実際の管理画面パスを使う
        $targetPath = str_replace('{admin}', $this->generateUrl('admin_homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH), $targetPath);

        $Member = $this->createRegisteredMemberAndLogin();
        $this->saveTargetPath($Member->getId(), $targetPath);

        $this->submitAuthCode($Member);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')));
    }

    /**
     * {admin} は管理画面トップのパス（例: /admin/）に置き換える
     *
     * @return \Iterator<string, array{string}>
     */
    public static function invalidTargetPathProvider(): \Iterator
    {
        yield 'protocol-relative' => ['//example.com/admin/'];
        yield 'absolute' => ['http://example.com/admin/'];
        yield 'backslash' => ['{admin}\\example.com'];
        yield 'outside admin' => ['/mypage/'];
        yield 'control character' => ["{admin}\r\nX-Injected: 1"];
    }

    /**
     * 別のメンバーが保存した遷移先は使わない
     */
    public function testAuthIgnoresTargetPathOfOtherMember(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createRegisteredMemberAndLogin();
        $this->saveTargetPath($Member->getId() + 1, $this->generateUrl('admin_order', [], UrlGeneratorInterface::ABSOLUTE_PATH));

        $this->submitAuthCode($Member);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')));
    }

    /**
     * 認証済みのメンバーが再設定画面でキーを更新した後は、保存された遷移先があっても管理画面トップへ戻る
     */
    public function testEditRedirectsToHomepageEvenIfTargetPathSaved(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createRegisteredMemberAndLogin();
        $this->submitAuthCode($Member);
        $this->saveTargetPath($Member->getId(), $this->generateUrl('admin_order', [], UrlGeneratorInterface::ABSOLUTE_PATH));

        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_setting_system_two_factor_auth_edit'));
        $authKey = $crawler->filter('input[name="admin_two_factor_auth[auth_key]"]')->attr('value');
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');
        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_setting_system_two_factor_auth_edit'), [
            'admin_two_factor_auth' => [
                'device_token' => $this->tfa->getCode($authKey),
                'auth_key' => $authKey,
                '_token' => $token,
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')));
    }

    /**
     * 2FAキー設定済みのメンバーを作成してログインする
     */
    private function createRegisteredMemberAndLogin(): Member
    {
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($this->twoFactorAuthService->createSecret());
        $this->entityManager->persist($Member);
        $this->entityManager->flush();
        $this->loginTo($Member);

        return $Member;
    }

    /**
     * 2FA認証画面を開き、正しいコードを送信する
     */
    private function submitAuthCode(Member $Member): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth'));
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');
        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth'), [
            'admin_two_factor_auth' => [
                'device_token' => $this->tfa->getCode($Member->getTwoFactorAuthKey()),
                '_token' => $token,
            ],
        ]);
    }

    /**
     * 2FA認証の後の遷移先をセッションへ直接保存する
     */
    private function saveTargetPath(int $memberId, string $targetPath): void
    {
        // セッション Cookie を発行させる
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth'));

        $session = $this->createSession($this->client);
        $session->set(TwoFactorAuthService::TARGET_PATH_SESSION_KEY, [
            'member_id' => $memberId,
            'path' => $targetPath,
        ]);
        $session->save();
    }

    /**
     * 正常系2: 2FA有効済み・未登録ユーザーのセットアップ成功
     * 管理画面 → ログイン → 2FAセットアップ画面 → セットアップ完了
     */
    public function testSetupSuccessWithUnregisteredUser()
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 2FA未設定の新規メンバーを作成
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey(null); // 未登録
        $this->entityManager->persist($Member);
        $this->entityManager->flush();

        // 新しいMemberでログイン
        $this->loginTo($Member);

        // 2FAセットアップ画面にアクセス
        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth_set'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        // フォームから秘密鍵とCSRFトークンを取得
        $authKey = $crawler->filter('input[name="admin_two_factor_auth[auth_key]"]')->attr('value');
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');

        // 正しいTOTPコードを生成して送信
        $validCode = $this->tfa->getCode($authKey);
        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth_set'), [
            'admin_two_factor_auth' => [
                'device_token' => $validCode,
                'auth_key' => $authKey,
                '_token' => $token,
            ],
        ]);

        // ホームにリダイレクトされることを確認（セットアップ完了）
        $this->assertTrue(
            $this->client->getResponse()->isRedirect($this->generateUrl('admin_homepage')),
            '2FAセットアップ完了後、ホームにリダイレクトされるべき'
        );

        // 2FAキーが保存されていることを確認（DBから再取得）
        $savedMember = $this->memberRepository->find($Member->getId());
        $this->assertNotNull($savedMember->getTwoFactorAuthKey(), '2FAキーが保存されているべき');
    }

    /**
     * 失敗系: 2FA認証失敗
     * 間違ったコードで認証を試みた場合、エラーメッセージが表示される
     */
    public function testAuthFailureWithInvalidCode()
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 2FA設定済みの新規メンバーを作成
        $authKey = $this->twoFactorAuthService->createSecret();
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($authKey);
        $this->entityManager->persist($Member);
        $this->entityManager->flush();

        // 新しいMemberでログイン
        $this->loginTo($Member);

        // 2FA認証画面にアクセス
        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        // CSRFトークンを取得
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');

        // 間違ったコードを送信
        $crawler = $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth'), [
            'admin_two_factor_auth' => [
                'device_token' => '000000', // 無効なコード
                '_token' => $token,
            ],
        ]);

        // リダイレクトされずに同じ画面に留まる（エラー表示）
        $this->assertFalse(
            $this->client->getResponse()->isRedirect(),
            '無効なコードの場合、リダイレクトされないべき'
        );

        // エラーメッセージが表示されていることを確認（text-dangerクラスで表示）
        $errorElement = $crawler->filter('.text-danger');
        $this->assertGreaterThan(0, $errorElement->count(), 'エラーメッセージが表示されるべき');
    }

    /**
     * 脆弱性テスト: MFAバイパス脆弱性
     * 2FAキーが設定済みのユーザーが2FA未認証状態で設定画面にアクセスした場合、
     * 認証画面にリダイレクトされることを確認
     */
    public function testSetRedirectsToAuthWhenTwoFactorAuthKeyAlreadyConfigured()
    {
        // 2FAが無効な場合はスキップ
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 2FA設定済みの新規メンバーを作成
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($this->twoFactorAuthService->createSecret());
        $this->entityManager->persist($Member);
        $this->entityManager->flush();

        // 新しいMemberでログインし直す
        $this->loginTo($Member);

        // 2FA未認証状態で設定画面にアクセス
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth_set'));

        $response = $this->client->getResponse();

        // 認証画面にリダイレクトされることを確認
        $this->assertTrue(
            $response->isRedirect($this->generateUrl('admin_two_factor_auth')),
            '2FAキー設定済みユーザーが未認証で設定画面にアクセスした場合、認証画面にリダイレクトされるべき。実際のレスポンス: Status='.$response->getStatusCode().', Location='.$response->headers->get('Location')
        );
    }

    /**
     * 回帰テスト(#6406): 権限管理で "/setting" が拒否URLに設定されていても、
     * 2段階認証の再設定画面にアクセスできること。
     *
     * 修正前は edit ルートが "/setting/system/two_factor_auth/edit" だったため
     * 拒否URL "/setting" の前方一致で AuthorityVoter に 403 で弾かれていた。
     */
    public function testEditIsNotForbiddenWhenSettingUrlIsDenied()
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        // 2FA設定済みの新規メンバーを作成
        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey($this->twoFactorAuthService->createSecret());
        $this->entityManager->persist($Member);

        // メンバーの権限に対して "/setting" 配下を拒否する権限設定を追加
        $AuthorityRole = new AuthorityRole();
        $AuthorityRole
            ->setDenyUrl('/setting')
            ->setAuthority($Member->getAuthority())
            ->setCreator($Member)
            ->setCreateDate(new \DateTime())
            ->setUpdateDate(new \DateTime());
        $this->entityManager->persist($AuthorityRole);
        $this->entityManager->flush();

        // 新しいMemberでログイン
        $this->loginTo($Member);

        // 2段階認証の再設定画面にアクセス
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_setting_system_two_factor_auth_edit'));

        // "/setting" 拒否設定下でも 403(アクセス拒否) にならないこと
        $this->assertNotSame(
            Response::HTTP_FORBIDDEN,
            $this->client->getResponse()->getStatusCode(),
            '"/setting" が拒否URLでも2段階認証の再設定画面はアクセス拒否されないべき'
        );
    }

    /**
     * base32 でない auth_key を送っても、入力エラーとして再表示する.
     */
    public function testSetupWithInvalidAuthKey(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey(null);
        $this->entityManager->persist($Member);
        $this->entityManager->flush();
        $this->loginTo($Member);

        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth_set'));
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');

        $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth_set'), [
            'admin_two_factor_auth' => [
                'device_token' => '123456',
                'auth_key' => 'invalid-key!',
                '_token' => $token,
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertNull($this->memberRepository->find($Member->getId())->getTwoFactorAuthKey());
    }

    /**
     * 保存済みの auth_key が base32 でなくても、認証画面は 500 にせず再入力のエラーにする.
     */
    public function testAuthWithStoredInvalidAuthKey(): void
    {
        if (!$this->twoFactorAuthService->isEnabled()) {
            $this->markTestSkipped('2FAが無効のためスキップ');
        }

        $Member = $this->createMember();
        $Member->setTwoFactorAuthEnabled(true);
        $Member->setTwoFactorAuthKey('invalid-key!');
        $this->entityManager->persist($Member);
        $this->entityManager->flush();
        $this->loginTo($Member);

        $crawler = $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_two_factor_auth'));
        $token = $crawler->filter('input[name="admin_two_factor_auth[_token]"]')->attr('value');

        $crawler = $this->client->request(Request::METHOD_POST, $this->generateUrl('admin_two_factor_auth'), [
            'admin_two_factor_auth' => [
                'device_token' => '123456',
                '_token' => $token,
            ],
        ]);

        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $this->assertGreaterThan(0, $crawler->filter('.text-danger')->count(), 'エラーメッセージが表示されるべき');
    }
}
