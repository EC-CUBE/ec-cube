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

namespace Eccube\Tests\DependencyInjection\Resource;

use Eccube\DependencyInjection\PluginDatabaseConnection;
use Eccube\DependencyInjection\Resource\PluginStateResource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PluginStateResourceTest extends TestCase
{
    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/eccube_plugin_state_'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove((string) $this->dir);

        parent::tearDown();
    }

    public function testToStateReturnsCodeToEnabledMapSortedByCode(): void
    {
        $state = PluginStateResource::toState([
            ['code' => 'Zebra', 'enabled' => 0],
            ['code' => 'Apple', 'enabled' => 1],
        ]);

        $this->assertSame(['Apple' => true, 'Zebra' => false], $state);
        // 比較でぶれないよう, コード順に並んでいること
        $this->assertSame(['Apple', 'Zebra'], array_keys($state));
    }

    public function testToStateSkipsRowsWithoutCode(): void
    {
        $this->assertSame([], PluginStateResource::toState([['enabled' => 1]]));
    }

    public function testIsFreshReturnsFalseWhenPluginStateChanged(): void
    {
        $path = $this->createDatabase();
        $connection = new PluginDatabaseConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $resource = new PluginStateResource(['Sample' => false], $connection);

        $this->assertTrue($resource->isFresh(time()), '同じ状態なら新鮮');

        (new \PDO('sqlite:'.$path))->exec("update dtb_plugin set enabled = 1 where code = 'Sample'");
        $this->assertFalse($resource->isFresh(time()), '有効・無効が変わったら作り直す');
    }

    /**
     * 接続できない・dtb_plugin が無い場合は判定できない. 作り直しても同じ状態にしかならないため, 古いとは扱わない.
     */
    public function testIsFreshWhenStateCannotBeRead(): void
    {
        $unreachable = new PluginDatabaseConnection(['driver' => 'pdo_sqlite', 'path' => $this->dir.'/missing/dir/eccube.db']);
        $this->assertTrue((new PluginStateResource(['Sample' => true], $unreachable))->isFresh(time()));

        $path = $this->dir.'/empty.db';
        (new \PDO('sqlite:'.$path))->exec('create table dummy (id integer)');
        $empty = new PluginDatabaseConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $this->assertTrue((new PluginStateResource(['Sample' => true], $empty))->isFresh(time()));
    }

    /**
     * 接続の作り方を持たない (以前の版で書き出された) リソースは, 一度作り直す.
     */
    public function testIsNotFreshWithoutConnection(): void
    {
        $resource = (new \ReflectionClass(PluginStateResource::class))->newInstanceWithoutConstructor();

        $this->assertFalse($resource->isFresh(time()));
    }

    private function createDatabase(): string
    {
        $path = $this->dir.'/eccube.db';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec('create table dtb_plugin (id integer primary key, code varchar(255), enabled boolean)');
        $pdo->exec("insert into dtb_plugin (code, enabled) values ('Sample', 0)");

        return $path;
    }
}
