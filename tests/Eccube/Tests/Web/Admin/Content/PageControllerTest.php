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

namespace Eccube\Tests\Web\Admin\Content;

use Eccube\Entity\Page;
use Eccube\Service\Content\PageContentService;
use Eccube\Tests\TwigNamespacePathTrait;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class PageControllerTest extends AbstractAdminWebTestCase
{
    use TwigNamespacePathTrait;

    public function testRoutingAdminContentPageIndex()
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('admin_content_page'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    public function testRoutingAdminContentPageEdit()
    {
        $this->client->request(Request::METHOD_GET,
            $this->generateUrl(
                'admin_content_page_edit',
                ['id' => 1]
            )
        );
        $this->assertTrue($this->client->getResponse()->isSuccessful());
    }

    public function testRoutingAdminContentPageDelete()
    {
        $redirectUrl = $this->generateUrl('admin_content_page');

        $this->client->request(Request::METHOD_DELETE,
            $this->generateUrl(
                'admin_content_page_delete',
                ['id' => 1]
            )
        );

        $actual = $this->client->getResponse()->isRedirect($redirectUrl);

        $this->assertTrue($actual);
    }

    public function testRoutingAdminContentPageDeleteFlgUser()
    {
        $redirectUrl = $this->generateUrl('admin_content_page');

        $Page = new Page();
        $Page->setEditType(Page::EDIT_TYPE_USER);
        $Page->setUrl('hogehoge');
        $this->entityManager->persist($Page);
        $this->entityManager->flush();

        $this->client->request(Request::METHOD_DELETE,
            $this->generateUrl(
                'admin_content_page_delete',
                ['id' => $Page->getId()]
            )
        );
        $this->assertTrue($this->client->getResponse()->isRedirect($redirectUrl));
    }

    public function testRoutingAdminContentPageEditName()
    {
        $client = $this->client;

        $templatePath = static::getContainer()->getParameter('eccube_theme_front_dir');
        $Page = $this->entityManager->getRepository(Page::class)->find(1);

        $source = static::getContainer()->get(Environment::class)
            ->getLoader()
            ->getSourceContext($Page->getFileName().'.twig')
            ->getCode();

        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_edit',
                ['id' => $Page->getId()]
            ),
            [
                'main_edit' => [
                    'name' => 'testtest',
                    'url' => $Page->getUrl(),
                    'file_name' => $Page->getFileName(),
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertTrue($client->getResponse()->isRedirect($this->generateUrl('admin_content_page_edit',
            ['id' => $Page->getId()])));

        $this->expected = 'testtest';
        $this->actual = $Page->getName();
        $this->verify();

        if (file_exists($templatePath.'/'.$Page->getFileName().'.twig')) {
            unlink($templatePath.'/'.$Page->getFileName().'.twig');
        }
    }

    public function testRoutingAdminContentPageWithCreate()
    {
        $client = $this->client;
        $faker = $this->getFaker();

        $templatePath = static::getContainer()->getParameter('eccube_theme_user_data_dir');

        $name = $faker->word();
        $source = $faker->realText();
        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_new'
            ),
            [
                'main_edit' => [
                    'name' => $name,
                    'url' => $name,
                    'file_name' => $name,
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertTrue($client->getResponse()->isRedirection());
        preg_match('|content/page/([0-9]+)/edit|', (string) $client->getResponse()->headers->get('Location'), $matches);
        $Page = $this->entityManager->getRepository(Page::class)->find($matches[1]);

        $this->expected = $name;
        $this->actual = $Page->getName();
        $this->verify();

        if (file_exists($templatePath.'/'.$Page->getFileName().'.twig')) {
            unlink($templatePath.'/'.$Page->getFileName().'.twig');
        }
    }

    /**
     * ユーザーが新しく作るページには "@" で始まるファイル名を付けられない (4.3 と同じ).
     *
     * ファイル名の正規表現が "@" を許すのは, プラグインが登録した既定ページの名前空間を通すため.
     */
    public function testRoutingAdminContentPageNewRejectsPluginNamespace(): void
    {
        $client = $this->client;
        $faker = $this->getFaker();

        $name = $faker->word();
        $code = 'Boomerang'.bin2hex(random_bytes(4));
        $crawler = $client->request(
            Request::METHOD_POST,
            $this->generateUrl('admin_content_page_new'),
            [
                'main_edit' => [
                    'name' => $name,
                    'url' => $name,
                    'file_name' => '@'.$code.'/'.$name,
                    'tpl_data' => 'body',
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertFalse($client->getResponse()->isRedirection(), '登録されない');
        $this->assertStringContainsString(
            'ファイル名の先頭に「@」は使用できません。',
            $crawler->filter('.invalid-feedback')->text()
        );
        $this->assertNotInstanceOf(Page::class, $this->entityManager->getRepository(Page::class)->findOneBy(['url' => $name]));
        $this->assertDirectoryDoesNotExist($this->pluginOverrideDir().'/'.$code);
        $this->assertDirectoryDoesNotExist(static::getContainer()->getParameter('eccube_theme_user_data_dir').'/@'.$code);
    }

    /**
     * プラグインが DB へ直接登録した, "@" で始まるファイル名を持つユーザーのページは,
     * 同じファイル名のままなら再保存できる. 別の "@" で始まるファイル名へは変更できない.
     *
     * ユーザーのページの "@" は名前空間ではなくディレクトリ名の一部で, フロントが描画する
     * "@user_data/@Code/xxx.twig" と同じ app/template/user_data/@Code/xxx.twig へ書き出す.
     */
    public function testRoutingAdminContentPageResavesExistingUserPageWithPluginNamespace(): void
    {
        $client = $this->client;
        $name = $this->getFaker()->word();
        $code = 'Boomerang'.bin2hex(random_bytes(4));
        $Page = $this->createPluginNamespacePage('@'.$code.'/'.$name, $name, Page::EDIT_TYPE_USER);
        $userDataDir = static::getContainer()->getParameter('eccube_theme_user_data_dir');
        $expectedPath = $userDataDir.'/@'.$code.'/'.$name.'.twig';

        try {
            $client->request(
                Request::METHOD_POST,
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()]),
                [
                    'main_edit' => [
                        'name' => $name,
                        'url' => $name,
                        'file_name' => '@'.$code.'/'.$name,
                        'tpl_data' => 'resaved',
                        '_token' => 'dummy',
                    ],
                ]
            );

            $this->assertTrue($client->getResponse()->isRedirect(
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()])
            ), '保存済みの値と同じなら再保存できる');
            $this->assertSame('resaved', file_get_contents($expectedPath), 'フロントが描画する user_data の配下へ書き出す');
            $client->request(Request::METHOD_GET, $this->generateUrl('user_data', ['route' => $name]));
            $this->assertStringContainsString('resaved', (string) $client->getResponse()->getContent(), 'フロントへ反映される');

            $crawler = $client->request(
                Request::METHOD_POST,
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()]),
                [
                    'main_edit' => [
                        'name' => $name,
                        'url' => $name,
                        'file_name' => '@'.$code.'/'.$name.'_changed',
                        'tpl_data' => 'changed',
                        '_token' => 'dummy',
                    ],
                ]
            );

            $this->assertFalse($client->getResponse()->isRedirection(), '別の "@" で始まるファイル名へは変更できない');
            $this->assertStringContainsString(
                'ファイル名の先頭に「@」は使用できません。',
                $crawler->filter('.invalid-feedback')->text()
            );
        } finally {
            (new Filesystem())->remove($userDataDir.'/@'.$code);
        }
    }

    /**
     * プラグインが登録した既定ページ (ファイル名 @PluginCode/xxx) を管理画面から保存すると,
     * 上書き用の app/template/plugin/PluginCode/xxx.twig へ書き出される (Issue #4904 の再現手順).
     *
     * 既定ページのファイル名は hidden で送られ, 保存時は保存済みの値へ戻される.
     * "@" を付けたまま書くと EccubeExtension が登録するパスと一致せず, 画面へ反映されない.
     *
     * @see \Eccube\DependencyInjection\EccubeExtension::configureTwigPaths()
     */
    public function testRoutingAdminContentPageEditSavesDefaultPageWithPluginNamespace(): void
    {
        $client = $this->client;
        $faker = $this->getFaker();

        $code = 'Boomerang'.bin2hex(random_bytes(4));
        $name = $faker->word();
        $fileName = '@'.$code.'/'.$name;
        $Page = $this->createPluginNamespacePage($fileName, 'logout', Page::EDIT_TYPE_DEFAULT);

        $pluginDir = $this->pluginOverrideDir();
        $expectedPath = $pluginDir.'/'.$code.'/'.$name.'.twig';
        $unexpectedPath = $pluginDir.'/@'.$code.'/'.$name.'.twig';
        $source = $faker->realText();

        // Issue #4904 の対象は有効なプラグインのページのため, 有効なプラグインとして扱わせる.
        // 無効なプラグインの名前空間は再構築の対象外で, 下の登録の有無が結果に効かなくなる
        static::getContainer()->set(PageContentService::class, $this->createPageContentServiceWithEnabledPlugins($code));
        // コンテナの再構築 (本物の cache:clear) は cache-clear グループの PageControllerCacheClearTest で確かめる.
        // ここでは上書き用ディレクトリを登録済みの状態にして, 再構築を起こさない.
        // 差し替えたサービスと登録を保存のリクエストへ引き継ぐため, カーネルを作り直さない
        $client->disableReboot();
        $this->registerTwigNamespacePath($code, $pluginDir.'/'.$code);
        // 再構築が起きないことを確かめる目印. 存在しないまま assertFileExists しても意味が無いため, 実行前に置く
        $marker = rtrim((string) static::getContainer()->getParameter('kernel.cache_dir'), '/').'/sample_'.$code;
        (new Filesystem())->dumpFile($marker, 'test');

        try {
            $client->request(
                Request::METHOD_POST,
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()]),
                [
                    'main_edit' => [
                        'name' => 'プラグインのページ',
                        'url' => $Page->getUrl(),
                        'file_name' => $fileName,
                        'tpl_data' => $source,
                        '_token' => 'dummy',
                    ],
                ]
            );

            $this->assertTrue($client->getResponse()->isRedirect(
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()])
            ));
            $this->assertSame($fileName, $this->entityManager->getRepository(Page::class)->find($Page->getId())?->getFileName());
            $this->assertFileExists($expectedPath, '@ を除いたパスへ書き出す');
            $this->assertFileDoesNotExist($unexpectedPath, '@ を含むパスへは書き出さない');
            $this->assertSame($source, file_get_contents($expectedPath));
            $this->assertFileExists($marker, '登録済みならコンテナを作り直さない');
        } finally {
            (new Filesystem())->remove([$pluginDir.'/'.$code, $pluginDir.'/@'.$code, $marker]);
        }
    }

    /**
     * @user_data に探索先を追加した環境では, フロントはそこにある本文を表示する.
     * 編集画面も同じ本文を読み戻す (書き込み先の app/template/user_data だけを見ると空になる).
     */
    public function testRoutingAdminContentPageEditReadsUserDataPageFromAdditionalPath(): void
    {
        $client = $this->client;
        $name = 'additional_'.bin2hex(random_bytes(4));
        $Page = $this->createPluginNamespacePage($name, $name, Page::EDIT_TYPE_USER);

        $additionalDir = sys_get_temp_dir().'/eccube_user_data_'.bin2hex(random_bytes(4));
        $source = '{% extends \'default_frame.twig\' %}';
        // 追加した探索先を編集画面のリクエストへ引き継ぐため, カーネルを作り直さない
        $client->disableReboot();
        $this->registerTwigNamespacePath('user_data', $additionalDir);
        (new Filesystem())->dumpFile($additionalDir.'/'.$name.'.twig', $source);

        try {
            $this->assertSame(
                $source,
                static::getContainer()->get(Environment::class)->getLoader()->getSourceContext('@user_data/'.$name.'.twig')->getCode(),
                'フロントと同じ解決では追加した探索先の本文になる'
            );

            $crawler = $client->request(
                Request::METHOD_GET,
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()])
            );

            $this->assertTrue($client->getResponse()->isSuccessful());
            $this->assertSame($source, $crawler->filter('#main_edit_tpl_data')->text());
        } finally {
            (new Filesystem())->remove($additionalDir);
        }
    }

    /**
     * 名前空間付きのファイル名を持つページの編集画面が開ける.
     *
     * 読み取り時に @user_data/ を前置すると "@user_data/@Boomerang/xxx.twig" という
     * 解決できない名前になり 500 になる. 保存経路だけを見ていると気付けない.
     */
    public function testRoutingAdminContentPageEditWithPluginNamespace(): void
    {
        $client = $this->client;
        $name = $this->getFaker()->word();
        // プラグインが dtb_page へ登録する既定ページ. url はプラグインのルーティング名
        $code = 'Boomerang'.bin2hex(random_bytes(4));
        $Page = $this->createPluginNamespacePage('@'.$code.'/'.$name, 'logout', Page::EDIT_TYPE_DEFAULT);

        $source = '{% extends \'default_frame.twig\' %}';
        $namespaceDir = $this->pluginOverrideDir().'/'.$code;
        $writtenPath = $namespaceDir.'/'.$name.'.twig';
        (new Filesystem())->dumpFile($writtenPath, $source);

        try {
            // 編集画面を開く. ここで名前空間を二重に付けると 500 になる
            $crawler = $client->request(
                Request::METHOD_GET,
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()])
            );
            $this->assertTrue(
                $client->getResponse()->isSuccessful(),
                '名前空間付きのページでも編集画面を開ける'
            );
            $this->assertSame(
                $source,
                $crawler->filter('#main_edit_tpl_data')->text(),
                '書き出したテンプレートを読み戻す'
            );
            $this->assertStringContainsString(
                'app/template/plugin',
                $crawler->filter('.card-body')->text(),
                '配置先を app/template/plugin として表示する'
            );
        } finally {
            (new Filesystem())->remove($namespaceDir);
        }
    }

    /**
     * 上位ディレクトリへ抜けるファイル名は受け付けない.
     *
     * 名前空間付き ("@" 始まり) のパターンは MainEditTypeTest で既定ページのフォームを使って確かめる.
     * 新規のユーザーのページでは "@" の検証が先に効くため, ここでは正規表現を検証できない.
     */
    public function testRoutingAdminContentPageRejectsPathTraversal(): void
    {
        $client = $this->client;
        $faker = $this->getFaker();

        foreach (['../../etc/passwd', 'hoge/../../etc/passwd'] as $fileName) {
            $name = $faker->word();
            $crawler = $client->request(
                Request::METHOD_POST,
                $this->generateUrl('admin_content_page_new'),
                [
                    'main_edit' => [
                        'name' => $name,
                        'url' => $name,
                        'file_name' => $fileName,
                        'tpl_data' => 'body',
                        '_token' => 'dummy',
                    ],
                ]
            );

            $this->assertFalse(
                $client->getResponse()->isRedirection(),
                sprintf('%s は登録されない', $fileName)
            );
            $this->assertGreaterThan(
                0,
                $crawler->filter('.invalid-feedback')->count(),
                sprintf('%s はバリデーションエラーになる', $fileName)
            );
        }
    }

    public function testAdminContentPageDuplicateWithEditTypeDefault()
    {
        $client = $this->client;

        $templatePath = static::getContainer()->getParameter('eccube_theme_front_dir');
        $Page = $this->entityManager->getRepository(Page::class)->find(42); // Shoppin/index

        $source = static::getContainer()->get(Environment::class)
            ->getLoader()
            ->getSourceContext($Page->getFileName().'.twig')
            ->getCode();

        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_edit',
                ['id' => $Page->getId()]
            ),
            [
                'main_edit' => [
                    'name' => 'testtest',
                    'url' => $Page->getUrl(),
                    'file_name' => $Page->getFileName(),
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertTrue($client->getResponse()->isRedirect($this->generateUrl('admin_content_page_edit',
            ['id' => $Page->getId()])));

        $this->expected = 'testtest';
        $this->actual = $Page->getName();
        $this->verify('EDIT_TYPE_DEFAULT 編集時はファイル名重複していても編集可能');

        if (file_exists($templatePath.'/'.$Page->getFileName().'.twig')) {
            unlink($templatePath.'/'.$Page->getFileName().'.twig');
        }
    }

    public function testAdminContentPageDuplicateWithEditTypeUser()
    {
        $client = $this->client;
        $faker = $this->getFaker();

        $templatePath = static::getContainer()->getParameter('eccube_theme_user_data_dir');

        $name = $faker->word();
        $source = $faker->realText();
        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_new'
            ),
            [
                'main_edit' => [
                    'name' => $name,
                    'url' => $name,
                    'file_name' => $name,
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertTrue($client->getResponse()->isRedirection());
        preg_match('|content/page/([0-9]+)/edit|', (string) $client->getResponse()->headers->get('Location'), $matches);
        $Page = $this->entityManager->getRepository(Page::class)->find($matches[1]);

        $this->expected = $name;
        $this->actual = $Page->getName();
        $this->verify('ページ新規作成');

        $source = static::getContainer()->get(Environment::class)
            ->getLoader()
            ->getSourceContext('@user_data/'.$Page->getFileName().'.twig')
            ->getCode();

        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_edit',
                ['id' => $Page->getId()]
            ),
            [
                'main_edit' => [
                    'name' => 'testtest',
                    'url' => $Page->getUrl(),
                    'file_name' => 'Shopping/index',
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertFalse(
            $client->getResponse()->isRedirect(
                $this->generateUrl('admin_content_page_edit', ['id' => $Page->getId()])),
            'ファイル名 Shopping/index は使用不可');

        $name = $faker->word();
        $source = $faker->realText();
        $client->request(
            Request::METHOD_POST,
            $this->generateUrl(
                'admin_content_page_new'
            ),
            [
                'main_edit' => [
                    'name' => $name,
                    'url' => $name,
                    'file_name' => $Page->getFileName(),
                    'tpl_data' => $source,
                    '_token' => 'dummy',
                ],
            ]
        );

        $this->assertFalse($client->getResponse()->isRedirection(), 'EDIT_TYPE_USER でファイル名の重複不可');

        if (file_exists($templatePath.'/'.$Page->getFileName().'.twig')) {
            unlink($templatePath.'/'.$Page->getFileName().'.twig');
        }
    }

    /**
     * 存在しないページ・範囲外の ID は 404 にする.
     */
    #[DataProvider(methodName: 'provideNotFoundId')]
    public function testEditNotFound(string $id): void
    {
        $this->client->request(
            Request::METHOD_GET,
            $this->generateUrl('admin_content_page_edit', ['id' => $id])
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideNotFoundId(): \Iterator
    {
        yield 'not found' => ['2147483647'];
        yield 'out of range' => ['2147483648'];
    }

    /**
     * プラグインが dtb_page へ直接登録する, 名前空間付きのファイル名を持つページを作る.
     */
    private function createPluginNamespacePage(string $fileName, string $url, int $editType): Page
    {
        $Page = (new Page())
            ->setName('プラグインのページ')
            ->setUrl($url)
            ->setFileName($fileName)
            ->setEditType($editType);
        $this->entityManager->persist($Page);
        $this->entityManager->flush();

        return $Page;
    }
}
