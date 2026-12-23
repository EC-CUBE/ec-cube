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

namespace Eccube\Tests\Service\PurchaseFlow\Processor;

use Eccube\Entity\Order;
use Eccube\Entity\ProductClass;
use Eccube\Entity\ProductStock;
use Eccube\Exception\ShoppingException;
use Eccube\Service\PurchaseFlow\Processor\StockReduceProcessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Tests\EccubeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class StockReduceProcessorTest extends EccubeTestCase
{
    private $processor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = static::getContainer()->get(StockReduceProcessor::class);
    }

    public function testPrepare()
    {
        // 在庫10の商品
        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('test', 1)->getProductClasses()[0];
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $ProductClass->setStockUnlimited(false);
        $ProductClass->setStock('10');
        $ProductClass->getProductStock()->setStock('10');

        // 数量3の受注
        $Customer = $this->createCustomer();
        $Order = $this->createOrderWithProductClasses($Customer, [$ProductClass]);
        $OrderItem = $Order->getProductOrderItems()[0];
        $OrderItem->setQuantity('3');

        $this->entityManager->persist($ProductClass);
        $this->entityManager->flush();

        $this->processor->prepare($Order, new PurchaseContext());

        // 在庫が減っている
        $ProductClass = $this->entityManager->find(ProductClass::class, $ProductClass->getId());
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $this->assertSame('7', $ProductClass->getStock());
    }

    public function testRollback()
    {
        // 在庫7の商品
        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('test', 1)->getProductClasses()[0];
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $ProductClass->setStockUnlimited(false);
        $ProductClass->setStock('7');
        $ProductClass->getProductStock()->setStock('7');

        // 数量3の受注
        $Customer = $this->createCustomer();
        $Order = $this->createOrderWithProductClasses($Customer, [$ProductClass]);
        $OrderItem = $Order->getProductOrderItems()[0];
        $OrderItem->setQuantity('3');

        $this->entityManager->persist($ProductClass);
        $this->entityManager->flush();

        $this->processor->rollback($Order, new PurchaseContext());

        // 在庫が戻っている
        $ProductClass = $this->entityManager->find(ProductClass::class, $ProductClass->getId());
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $this->assertSame('10', $ProductClass->getStock());
    }

    public function testMultiShipping()
    {
        // 在庫10の商品
        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('test', 1)->getProductClasses()[0];
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $ProductClass->setStockUnlimited(false);
        $ProductClass->setStock('10');
        $ProductClass->getProductStock()->setStock('10');

        // 数量3の受注
        $Customer = $this->createCustomer();
        $Order = $this->createOrderWithProductClasses($Customer, [$ProductClass, $ProductClass]);
        $OrderItem = $Order->getProductOrderItems()[0];
        $OrderItem->setQuantity('3');
        // 数量7の受注
        $OrderItem = $Order->getProductOrderItems()[1];
        $OrderItem->setQuantity('7');

        $this->entityManager->persist($ProductClass);
        $this->entityManager->flush();

        $this->processor->prepare($Order, new PurchaseContext());

        // 複数のOrderItemで同じProductClassの場合、合算した在庫数が減っている
        $ProductClass = $this->entityManager->find(ProductClass::class, $ProductClass->getId());
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $this->assertSame('0', $ProductClass->getStock());
    }

    /**
     * 読み込んだ在庫の行が, ロックする前に削除されていた場合 (在庫の重複行の統合等) は例外とする.
     * そのまま更新すると UPDATE が 0 件で終わり, 在庫の減算が失われるため.
     */
    #[DataProvider(methodName: 'provideProcess')]
    public function testThrowsWhenProductStockDeleted(string $method): void
    {
        $Order = $this->createOrderAndReload('10', '3');
        $ProductStock = $Order->getProductOrderItems()[0]->getProductClass()->getProductStock();
        $this->assertInstanceOf(ProductStock::class, $ProductStock);
        $this->assertSame('10', $ProductStock->getStock());
        // 購入処理が在庫の行を読み込んだ後に, 別の処理がその行を削除した状態を再現する
        $this->entityManager->getConnection()->executeStatement('DELETE FROM dtb_product_stock WHERE id = ?', [$ProductStock->getId()]);

        // 購入処理と同じく, ロックはトランザクションの中で取る
        $this->entityManager->beginTransaction();
        try {
            $this->expectException(ShoppingException::class);
            $this->processor->{$method}($Order, new PurchaseContext());
        } finally {
            $this->entityManager->rollback();
        }
    }

    /**
     * 読み込んだ後に在庫が変わっていた場合は, ロックした行を読み直した値から計算する.
     *
     * 既存の正常系は Generator がロック済みの目印 (setProductClassId()) を付けるため, ロックと読み直しを通らない.
     * このテストが守るのは, 行を読み直すこと (Query::HINT_REFRESH) まで.
     * 別の接続で確定した減算を MySQL の REPEATABLE READ で上書きする経路は, DAMA DoctrineTestBundle で
     * 1 つの接続のトランザクションに包まれるため再現できない (同じ接続の更新は修正前の refresh() でも見える).
     */
    #[DataProvider(methodName: 'provideProcessWithExpectedStock')]
    public function testUsesLockedReadWhenStockChanged(string $method, string $expected): void
    {
        $Order = $this->createOrderAndReload('10', '3');
        $ProductStock = $Order->getProductOrderItems()[0]->getProductClass()->getProductStock();
        $this->assertInstanceOf(ProductStock::class, $ProductStock);
        $this->assertSame('10', $ProductStock->getStock());
        // 購入処理が在庫を読み込んだ後に, 別の処理が在庫を 10 → 8 に変えた状態を再現する
        $this->entityManager->getConnection()->executeStatement('UPDATE dtb_product_stock SET stock = 8 WHERE id = ?', [$ProductStock->getId()]);

        // 購入処理と同じく, ロックはトランザクションの中で取る
        $this->entityManager->beginTransaction();
        try {
            $this->processor->{$method}($Order, new PurchaseContext());
            $this->assertSame($expected, $ProductStock->getStock());
        } finally {
            $this->entityManager->rollback();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideProcessWithExpectedStock(): iterable
    {
        yield 'prepare' => ['prepare', '5'];
        yield 'rollback' => ['rollback', '11'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideProcess(): iterable
    {
        yield 'prepare' => ['prepare'];
        yield 'rollback' => ['rollback'];
    }

    /**
     * 在庫 $stock の商品を数量 $quantity で受注し, エンティティマネージャを空にして受注を読み直す.
     */
    private function createOrderAndReload(string $stock, string $quantity): Order
    {
        $ProductClass = $this->createProduct('test', 1)->getProductClasses()[0];
        $this->assertInstanceOf(ProductClass::class, $ProductClass);
        $ProductClass->setStockUnlimited(false);
        $ProductClass->setStock($stock);
        $ProductClass->getProductStock()->setStock($stock);

        $Order = $this->createOrderWithProductClasses($this->createCustomer(), [$ProductClass]);
        $Order->getProductOrderItems()[0]->setQuantity($quantity);
        $this->entityManager->persist($ProductClass);
        $this->entityManager->flush();
        $orderId = $Order->getId();
        $this->entityManager->clear();

        $Order = $this->entityManager->find(Order::class, $orderId);
        $this->assertInstanceOf(Order::class, $Order);

        return $Order;
    }
}
