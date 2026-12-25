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

namespace Eccube\Tests\Security\Voter;

use Eccube\Common\EccubeConfig;
use Eccube\Entity\AuthorityRole;
use Eccube\Repository\AuthorityRoleRepository;
use Eccube\Security\Voter\AuthorityVoter;
use Eccube\Tests\EccubeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class AuthorityVoterTest extends EccubeTestCase
{
    protected ?AuthorityRoleRepository $authorityRoleRepository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorityRoleRepository = $this->entityManager->getRepository(AuthorityRole::class);
        $this->eccubeConfig = static::getContainer()->get(EccubeConfig::class);
    }

    /**
     * @param mixed $accessUrl
     * @param mixed $expected
     */
    #[DataProvider(methodName: 'voteProvider')]
    public function testVote(array $deniedUrls, $accessUrl, $expected)
    {
        $request = $this->createMock(Request::class);
        $request->method('getPathInfo')->willReturn($accessUrl);

        /** @var RequestStack&MockObject $requestStack */
        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getMainRequest')->willReturn($request);

        $voter = new AuthorityVoter($this->authorityRoleRepository, $requestStack, $this->eccubeConfig);

        $Member = $this->createMember();

        foreach ($deniedUrls as $denyUrl) {
            $AuthorityRole = new AuthorityRole();
            $AuthorityRole->setDenyUrl($denyUrl);
            $AuthorityRole->setAuthority($Member->getAuthority());
            $this->entityManager->persist($AuthorityRole);
            $this->entityManager->flush();
        }

        /** @var TokenInterface&MockObject $token */
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($Member);

        $this->assertEquals($expected, $voter->vote($token, null, []));
    }

    /**
     * 回帰: ファイル管理の表示/DL/削除ルートは file_manager の配下に置き、
     * deny_url(/content/file_manager) の前方一致で一括拒否できるようにする。
     */
    public function testFileManagementRoutesAreUnderFileManagerPrefix(): void
    {
        $router = static::getContainer()->get('router');
        $base = $router->generate('admin_content_file');
        foreach (['admin_content_file_view', 'admin_content_file_download', 'admin_content_file_delete'] as $name) {
            $path = $router->generate($name);
            $this->assertStringStartsWith(
                $base.'/',
                $path,
                $name.' は '.$base.' 配下に無いと deny_url で一括拒否できない'
            );
        }
    }

    public static function voteProvider(): \Iterator
    {
        yield [[], '/admin/content', VoterInterface::ACCESS_GRANTED];
        yield [['/content'], '/admin/content', VoterInterface::ACCESS_DENIED];
        yield [['/content'], '/admin/content/page', VoterInterface::ACCESS_DENIED];
        yield [['/content'], '/content', VoterInterface::ACCESS_GRANTED];
        yield [['/content'], '/admin', VoterInterface::ACCESS_GRANTED];
        yield [['/content'], '/admin/product', VoterInterface::ACCESS_GRANTED];

        // ファイル管理を deny すると、配下の表示/DL/削除も拒否される
        yield [['/content/file_manager'], '/admin/content/file_manager/view', VoterInterface::ACCESS_DENIED];
        yield [['/content/file_manager'], '/admin/content/file_manager/download', VoterInterface::ACCESS_DENIED];
        yield [['/content/file_manager'], '/admin/content/file_manager/delete', VoterInterface::ACCESS_DENIED];

        // 正規表現として照合できない deny_url は、どこを拒否する意図か分からないため、すべて拒否する(フェイルクローズ)
        yield [['/content/(file'], '/admin/content/file_manager', VoterInterface::ACCESS_DENIED];
        yield [['/content/file_manager['], '/admin/content/file_manager', VoterInterface::ACCESS_DENIED];
        yield [['/content/(file'], '/admin/product', VoterInterface::ACCESS_DENIED];
        yield [['/a)|(b'], '/admin/product', VoterInterface::ACCESS_DENIED];
        // 正しい deny_url と並んでいても、不正なものがあれば拒否する
        yield [['/setting', '/content/(file'], '/admin/product', VoterInterface::ACCESS_DENIED];
    }
}
