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

namespace Eccube\Tests\Service;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\Member;
use Eccube\Service\TwoFactorAuthService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final class TwoFactorAuthServiceTest extends TestCase
{
    private const AUTH_KEY = 'JBSWY3DPEHPK3PXP';

    /**
     * 検証に成功した Cookie は, 同じセッションの間パスワードハッシュの検証を繰り返さない.
     */
    public function testIsAuthVerifiesCookieOnlyOncePerSession(): void
    {
        $hasher = $this->createHasher($this->once());
        $session = $this->createSession();
        $Member = $this->createTwoFactorAuthMember(self::AUTH_KEY);

        // サービスはリクエストごとに作られる
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->createService($hasher, $session, 'valid')->isAuth($Member));
        }
    }

    /**
     * セッションが変われば, 改めて検証する.
     */
    public function testIsAuthVerifiesAgainInAnotherSession(): void
    {
        $hasher = $this->createHasher($this->exactly(2));
        $Member = $this->createTwoFactorAuthMember(self::AUTH_KEY);

        $this->assertTrue($this->createService($hasher, $this->createSession(), 'valid')->isAuth($Member));
        $this->assertTrue($this->createService($hasher, $this->createSession(), 'valid')->isAuth($Member));
    }

    /**
     * 検証済みのセッションでも, Cookie の key が違えば認証済みにしない. 失敗した検証は残さない.
     */
    public function testIsAuthRejectsAnotherCookieInVerifiedSession(): void
    {
        $hasher = $this->createHasher($this->exactly(3));
        $session = $this->createSession();
        $Member = $this->createTwoFactorAuthMember(self::AUTH_KEY);

        $this->assertTrue($this->createService($hasher, $session, 'valid')->isAuth($Member));
        $this->assertFalse($this->createService($hasher, $session, 'forged')->isAuth($Member));
        $this->assertFalse($this->createService($hasher, $session, 'forged')->isAuth($Member));
    }

    /**
     * 検証済みのセッションでも, 2段階認証キーが再設定されたら以前の Cookie を認証済みにしない.
     */
    public function testIsAuthRejectsVerifiedCookieAfterAuthKeyChanged(): void
    {
        $hasher = $this->createHasher($this->exactly(2));
        $session = $this->createSession();

        $this->assertTrue($this->createService($hasher, $session, 'valid')->isAuth($this->createTwoFactorAuthMember(self::AUTH_KEY)));
        $this->assertFalse($this->createService($hasher, $session, 'valid')->isAuth($this->createTwoFactorAuthMember('ANOTHERKEY')));
    }

    /**
     * 検証済みのセッションでも, Cookie の有効日数を過ぎたら認証済みにしない.
     */
    public function testIsAuthRejectsExpiredCookieInVerifiedSession(): void
    {
        $hasher = $this->createHasher($this->once());
        $session = $this->createSession();
        $Member = $this->createTwoFactorAuthMember(self::AUTH_KEY);

        $this->assertTrue($this->createService($hasher, $session, 'valid')->isAuth($Member));
        $this->assertFalse($this->createService($hasher, $session, 'valid', time() - 15 * 24 * 60 * 60)->isAuth($Member));
    }

    private function createHasher(InvocationOrder $rule): PasswordHasherInterface&MockObject
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects($rule)
            ->method('verify')
            ->willReturnCallback(fn (string $hashed, string $plain): bool => 'valid' === $hashed && '1'.self::AUTH_KEY === $plain);

        return $hasher;
    }

    private function createSession(): Session
    {
        return new Session(new MockArraySessionStorage());
    }

    private function createTwoFactorAuthMember(string $authKey): Member
    {
        $Member = (new Member())->setTwoFactorAuthKey($authKey);
        (new \ReflectionProperty(Member::class, 'id'))->setValue($Member, 1);

        return $Member;
    }

    private function createService(PasswordHasherInterface $hasher, Session $session, string $cookieKey, ?int $date = null): TwoFactorAuthService
    {
        $request = new Request(cookies: [
            TwoFactorAuthService::DEFAULT_COOKIE_NAME => json_encode([1 => ['key' => $cookieKey, 'date' => $date ?? time()]]),
        ]);
        $request->setSession($session);
        $requestStack = new RequestStack([$request]);

        $hasherFactory = $this->createStub(PasswordHasherFactoryInterface::class);
        $hasherFactory->method('getPasswordHasher')->willReturn($hasher);

        return new TwoFactorAuthService($this->createStub(EccubeConfig::class), $hasherFactory, $requestStack);
    }
}
