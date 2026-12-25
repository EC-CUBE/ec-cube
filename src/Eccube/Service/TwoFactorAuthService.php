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

namespace Eccube\Service;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\Member;
use RobThree\Auth\Providers\Qr\QRServerProvider;
use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\TwoFactorAuthException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

class TwoFactorAuthService
{
    /**
     * @var int デフォルトの認証の有効日数
     */
    public const DEFAULT_EXPIRE_DATE = 14;

    /**
     * @var string Cookieに保存する時のキー名
     */
    public const DEFAULT_COOKIE_NAME = 'eccube_2fa';

    /**
     * @var string 2段階認証の後に戻る URL を保存するセッションのキー名
     */
    public const TARGET_PATH_SESSION_KEY = 'eccube.admin.two_factor_auth.target_path';

    /**
     * @var string 検証済みの 2段階認証 Cookie を保存するセッションのキー名
     */
    public const VERIFIED_SESSION_KEY = 'eccube.admin.two_factor_auth.verified';

    protected ?Request $request;

    protected string $cookieName = self::DEFAULT_COOKIE_NAME;

    protected int $expire = self::DEFAULT_EXPIRE_DATE;

    protected TwoFactorAuth $tfa;

    /**
     * constructor.
     */
    public function __construct(
        protected EccubeConfig $eccubeConfig,
        protected PasswordHasherFactoryInterface $passwordHasherFactory,
        protected RequestStack $requestStack,
    ) {
        $this->request = $this->requestStack->getCurrentRequest();
        // v3 では QR プロバイダの注入が必須。QR 生成はテンプレート側(JS)で行い
        // ライブラリの getQRCodeImage() は呼ばないため、注入しても外部通信は発生しない。
        $this->tfa = new TwoFactorAuth(new QRServerProvider());

        if ($this->eccubeConfig->get('eccube_2fa_cookie_name')) {
            $this->cookieName = $this->eccubeConfig->get('eccube_2fa_cookie_name');
        }

        $expire = $this->eccubeConfig->get('eccube_2fa_expire');
        if ($expire || $expire === '0') {
            $this->expire = (int) $expire;
        }
    }

    public function isAuth(Member $Member): bool
    {
        // テスト環境ではコンストラクタ時点でリクエストが存在しない場合があるため、
        // requestStackから現在のリクエストを再取得する
        $request = $this->request ?? $this->requestStack->getCurrentRequest();
        if ($request && $json = $request->cookies->get($this->cookieName)) {
            $configs = json_decode($json);

            if (
                $configs
                && isset($configs->{$Member->getId()})
                && ($config = $configs->{$Member->getId()})
                && property_exists($config, 'key')
                && $this->verifyCookieKey($request, $Member, (string) $config->key)
                && (
                    $this->expire == 0
                    || (property_exists($config, 'date') && ($config->date && $config->date > date('U', strtotime('-'.$this->expire.' day'))))
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cookie の key が、このメンバーの 2段階認証キーから作られたものかを検証する.
     *
     * パスワードハッシュの検証は意図的に重い処理で、管理画面への全リクエスト（商品画像の読み込み等も含む）で
     * 実行すると応答が遅くなる。検証に成功した組み合わせをセッションに残し、同じセッションでは検証を繰り返さない。
     * Cookie の key・メンバー・2段階認証キーのどれかが変われば一致しなくなり、改めて検証する。
     */
    private function verifyCookieKey(Request $request, Member $Member, string $key): bool
    {
        $plain = $Member->getId().$Member->getTwoFactorAuthKey();
        $session = $request->hasSession() ? $request->getSession() : null;
        $verified = hash_hmac('sha256', $key, $plain);

        $saved = $session?->get(self::VERIFIED_SESSION_KEY);
        if (is_string($saved) && hash_equals($verified, $saved)) {
            return true;
        }

        if (!$this->passwordHasherFactory->getPasswordHasher($Member)->verify($key, $plain)) {
            return false;
        }

        $session?->set(self::VERIFIED_SESSION_KEY, $verified);

        return true;
    }

    public function createAuthedCookie(Member $Member): Cookie
    {
        $hasher = $this->passwordHasherFactory->getPasswordHasher($Member);
        $encodedString = $hasher->hash($Member->getId().$Member->getTwoFactorAuthKey());

        $configs = json_decode('{}');
        if ($json = $this->request->cookies->get($this->cookieName)) {
            $configs = json_decode($json);
        }
        $configs->{$Member->getId()} = [
            'key' => $encodedString,
            'date' => time(),
        ];

        return new Cookie(
            $this->cookieName, // name
            json_encode($configs), // value
            $this->expire == 0 ? 0 : time() + ($this->expire * 24 * 60 * 60), // expire
            $this->request->getBasePath().'/'.$this->eccubeConfig->get('eccube_admin_route'), // path
            null, // domain
            $this->eccubeConfig->get('eccube_force_ssl') ? true : false, // secure
            true, // httpOnly
            false, // raw
            $this->eccubeConfig->get('eccube_force_ssl') ? Cookie::SAMESITE_NONE : null // sameSite
        );
    }

    public function verifyCode(string $authKey, string $token): bool
    {
        try {
            return $this->tfa->verifyCode($authKey, $token, 2);
        } catch (TwoFactorAuthException) {
            // 鍵が base32 でない場合は認証失敗として扱う
            return false;
        }
    }

    /**
     * 2段階認証の後に戻る URL を保存する.
     *
     * @param string $targetPath 開こうとした URL（Request::getRequestUri() の値）
     */
    public function saveTargetPath(Member $Member, string $targetPath): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request || !$request->hasSession()) {
            return;
        }

        $request->getSession()->set(self::TARGET_PATH_SESSION_KEY, [
            'member_id' => $Member->getId(),
            'path' => $targetPath,
        ]);
    }

    /**
     * 保存した URL を取り出して削除する.
     *
     * 同じメンバーが保存した、管理画面配下のパスである場合だけ返す。
     */
    public function consumeTargetPath(Member $Member): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request || !$request->hasSession()) {
            return null;
        }

        $saved = $request->getSession()->remove(self::TARGET_PATH_SESSION_KEY);
        if (!is_array($saved) || ($saved['member_id'] ?? null) !== $Member->getId()) {
            return null;
        }

        $targetPath = $saved['path'] ?? null;
        $adminPath = $request->getBasePath().'/'.$this->eccubeConfig->get('eccube_admin_route').'/';
        if (
            !is_string($targetPath)
            || !str_starts_with($targetPath, $adminPath)
            // バックスラッシュ・制御文字を含むものは使わない
            || preg_match('/[\\\\\x00-\x1f\x7f]/', $targetPath)
        ) {
            return null;
        }

        return $targetPath;
    }

    public function createSecret(): string
    {
        return $this->tfa->createSecret();
    }

    public function isEnabled(): bool
    {
        $enabled = $this->eccubeConfig->get('eccube_2fa_enabled');
        if (is_string($enabled) && $enabled === '0' || $enabled === false) {
            return false;
        }

        return true;
    }
}
