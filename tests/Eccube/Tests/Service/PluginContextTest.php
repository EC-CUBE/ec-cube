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

use Eccube\Service\PluginContext;
use Symfony\Component\Filesystem\Filesystem;

final class PluginContextTest extends AbstractServiceTestCase
{
    /**
     * @var list<string>|null
     */
    private ?array $pluginDirs = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->pluginDirs ?? []);
        parent::tearDown();
    }

    /**
     * 複数のパッケージを 1 回で削除する場合, プラグインごとに setCode() するため,
     * 切り替えた後は切り替えたプラグインの composer.json を読む.
     */
    public function testSetCodeDiscardsCachedComposerJson(): void
    {
        $first = $this->createPluginDir(['Plugin\First\Entity']);
        $second = $this->createPluginDir(['Plugin\Second\Entity']);

        $context = new PluginContext($this->eccubeConfig);

        $context->setCode($first);
        $this->assertSame(['Plugin\First\Entity'], $context->getExtraEntityNamespaces());

        $context->setCode($second);
        $this->assertSame(['Plugin\Second\Entity'], $context->getExtraEntityNamespaces());
    }

    /**
     * @param list<string> $entityNamespaces
     */
    private function createPluginDir(array $entityNamespaces): string
    {
        $code = 'dummyPluginContext'.mt_rand();
        $dir = $this->eccubeConfig->get('kernel.project_dir').'/app/Plugin/'.$code;
        mkdir($dir);
        $this->pluginDirs[] = $dir;
        file_put_contents($dir.'/composer.json', json_encode([
            'name' => 'ec-cube/'.strtolower($code),
            'extra' => ['code' => $code, 'entity-namespaces' => $entityNamespaces],
        ]));

        return $code;
    }
}
