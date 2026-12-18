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

namespace Eccube\Security\Voter;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\Member;
use Eccube\Repository\AuthorityRoleRepository;
use Eccube\Security\AuthorityDenyUrlMatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class AuthorityVoter implements VoterInterface
{
    public function __construct(protected AuthorityRoleRepository $authorityRoleRepository, protected RequestStack $requestStack, protected EccubeConfig $eccubeConfig)
    {
    }

    /**
     * @param array<mixed> $attributes
     */
    #[\Override]
    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $path = null;

        try {
            $request = $this->requestStack->getMainRequest();
        } catch (\RuntimeException) {
            // requestが取得できない場合、棄権する(テストプログラムで不要なため)
            return VoterInterface::ACCESS_ABSTAIN;
        }

        if (is_object($request)) {
            $path = rawurldecode($request->getPathInfo());
        }

        $Member = $token->getUser();
        if ($Member instanceof Member) {
            // 管理者のロールをチェック
            $AuthorityRoles = $this->authorityRoleRepository->findBy(['Authority' => $Member->getAuthority()]);
            $adminRoute = $this->eccubeConfig->get('eccube_admin_route');

            foreach ($AuthorityRoles as $AuthorityRole) {
                // 許可しないURLが含まれていればアクセス拒否
                $matched = AuthorityDenyUrlMatcher::match('/'.$adminRoute, (string) $AuthorityRole->getDenyUrl(), (string) $path);
                // 照合できない場合(正規表現として不正、バックトラック上限など)も拒否する(フェイルオープンの防止)。
                // どこを拒否する意図だったかは分からないため、文字どおりの一致などで補わない。
                if (null === $matched) {
                    // 管理画面のすべての URL が拒否されるため、原因の権限設定を特定できるよう記録する。
                    log_error('拒否URLを正規表現として照合できないため、アクセスを拒否しました。権限設定の拒否URLを確認してください。', [
                        'authority_role_id' => $AuthorityRole->getId(),
                        'deny_url' => $AuthorityRole->getDenyUrl(),
                        'preg_last_error' => preg_last_error_msg(),
                    ]);

                    return VoterInterface::ACCESS_DENIED;
                }
                if ($matched) {
                    return VoterInterface::ACCESS_DENIED;
                }
            }
        }

        return VoterInterface::ACCESS_GRANTED;
    }
}
