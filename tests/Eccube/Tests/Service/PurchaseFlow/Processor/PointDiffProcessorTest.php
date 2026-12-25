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

use Eccube\Entity\Customer;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Entity\OrderItem;
use Eccube\Repository\Master\OrderStatusRepository;
use Eccube\Service\PurchaseFlow\Processor\PointDiffProcessor;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseException;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Eccube\Tests\EccubeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PointDiffProcessorTest extends EccubeTestCase
{
    private ?PointDiffProcessor $processor = null;

    private ?PointProcessor $pointProcessor = null;

    private ?OrderStatusRepository $OrderStatusRepository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = static::getContainer()->get(PointDiffProcessor::class);
        $this->pointProcessor = static::getContainer()->get(PointProcessor::class);
        $this->OrderStatusRepository = $this->entityManager->getRepository(OrderStatus::class);
    }

    /**
     * @param $beforeUsePoint int 編集前の利用ポイント
     * @param $afterUsePoint int 編集後の利用ポイント
     * @param $customerPoint int 保有ポイント
     * @param $isError boolean エラーかどうか
     */
    #[DataProvider(methodName: 'usePointOverCustomerPointProvider')]
    public function testUsePointOverCustomerPoint($beforeUsePoint, $afterUsePoint, $customerPoint, $isError)
    {
        $Customer = new Customer();
        $Customer->setPoint((string) $customerPoint);

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];

        $OrderStatus = $this->OrderStatusRepository->find(OrderStatus::NEW);

        // 編集前の受注
        $BeforeOrder = new Order();
        $BeforeOrder->setOrderStatus($OrderStatus);
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint((string) $beforeUsePoint);
        $BeforeOrder->addOrderItem($this->newOrderItem($ProductClass, 1000, 1));

        // 編集後の受注
        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($OrderStatus);
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint((string) $afterUsePoint);
        $AfterOrder->addOrderItem($this->newOrderItem($ProductClass, 1000, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderValidator($this->processor);
        $result = $purchaseFlow->validate($AfterOrder, new PurchaseContext($BeforeOrder, $Customer));

        $this->assertEquals($isError, $result->hasError());

        if ($isError) {
            $this->assertSame('利用ポイントが所有ポイントを上回っています。', $result->getErrors()[0]->getMessage());
        }
    }

    public static function usePointOverCustomerPointProvider(): \Iterator
    {
        yield [0, 0, 0, false];
        yield [0, 0, 10, false];
        yield [0, 10, 0, true];
        yield [0, 10, 9, true];
        yield [0, 10, 10, false];
        yield [0, 10, 11, false];
        yield [10, 0, 0, false];
        yield [10, 10, 0, false];
        yield [10, 11, 0, true];
        yield [10, 20, 0, true];
        yield [10, 20, 9, true];
        yield [10, 20, 10, false];
        yield [10, 20, 11, false];
        yield [0, 0, -10, false];
        yield [20, 10, -10, false];
        yield [10, 10, -10, false];
        yield [20, 9, -10, false];
        yield [20, 11, -10, false];
        yield [10, 20, -10, true];
        yield [11, 20, -10, true];
        yield [9, 20, -10, true];
        yield [10, 20, -10, true];
    }

    /**
     * @param $beforeUsePoint int 編集前の利用ポイント
     * @param $afterUsePoint int 編集後の利用ポイント
     * @param $isError boolean エラーかどうか
     */
    #[DataProvider(methodName: 'usePointOverPriceProvider')]
    public function testUsePointOverPrice($beforeUsePoint, $afterUsePoint, $isError)
    {
        $price = 100; // 商品の値段

        $Customer = new Customer();
        $Customer->setPoint('10000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];

        $OrderStatus = $this->OrderStatusRepository->find(OrderStatus::NEW);

        // 編集前の受注
        $BeforeOrder = new Order();
        $BeforeOrder->setOrderStatus($OrderStatus);
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint((string) $beforeUsePoint);
        $BeforeOrder->addOrderItem($this->newOrderItem($ProductClass, $price, 1));

        // 編集後の受注
        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($OrderStatus);
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint((string) $afterUsePoint);
        $AfterOrder->addOrderItem($this->newOrderItem($ProductClass, $price, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addDiscountProcessor($this->pointProcessor); // Preprocessorでポイント明細を作成してtotalを計算し直す必要がある
        $purchaseFlow->addItemHolderValidator($this->processor);
        $result = $purchaseFlow->validate($AfterOrder, new PurchaseContext($BeforeOrder, $Customer));

        $this->assertEquals($isError, $result->hasError());

        if ($isError) {
            $errors = $result->getErrors();
            $error = array_shift($errors); // PointDiffProcessorがsuccess, PointProcessorがerrorを返すので.
            $this->assertSame('利用ポイントがお支払い金額を上回っています。', $error->getMessage());
        }
    }

    public static function usePointOverPriceProvider(): \Iterator
    {
        yield [0, 0, false];
        yield [0, 99, false];
        yield [0, 100, false];
        yield [0, 101, true];
        yield [50, 0, false];
        yield [50, 99, false];
        yield [50, 100, false];
        yield [50, 101, true];
    }

    /**
     * @param $beforeUsePoint int 編集前の利用ポイント
     * @param $afterUsePoint int 編集後の利用ポイント
     * @param $userUsePoint int 期待する会員のポイント
     *
     * @throws PurchaseException
     */
    #[DataProvider(methodName: 'useReduceCustomerPointProvider')]
    public function testReduceCustomerPoint($beforeUsePoint, $afterUsePoint, $userUsePoint)
    {
        $Customer = new Customer();
        $Customer->setPoint('100');

        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];

        $OrderStatus = $this->OrderStatusRepository->find(OrderStatus::NEW);

        // 編集前の受注
        $BeforeOrder = new Order();
        $this->assertInstanceOf(OrderStatus::class, $OrderStatus);
        $BeforeOrder->setOrderStatus($OrderStatus);
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint((string) $beforeUsePoint);
        $BeforeOrder->addOrderItem($this->newOrderItem($ProductClass, 100, 1));

        // 編集後の受注
        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($OrderStatus);
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint((string) $afterUsePoint);
        $AfterOrder->addOrderItem($this->newOrderItem($ProductClass, 100, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext($BeforeOrder, $Customer);
        $purchaseFlow->validate($AfterOrder, $context);
        $purchaseFlow->prepare($AfterOrder, $context);
        $purchaseFlow->commit($AfterOrder, $context);

        $this->assertEquals($userUsePoint, $Customer->getPoint());
    }

    public static function useReduceCustomerPointProvider(): \Iterator
    {
        yield [0, 0, 100];
        yield [0, 10, 90];
        yield [50, 40, 110];
        yield [50, 50, 100];
        yield [50, 60, 90];
    }

    /**
     * @param $orderStatusId int 受注ステータス
     * @param $isChange boolean 変更されたかどうか
     *
     * @throws PurchaseException
     */
    #[DataProvider(methodName: 'usePointEachOrderStatusProvider')]
    public function testUsePointEachOrderStatus($orderStatusId, $isChange)
    {
        $Customer = new Customer();
        $Customer->setPoint('100');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];

        $OrderStatus = $this->OrderStatusRepository->find($orderStatusId);

        // 編集前の受注
        $BeforeOrder = new Order();
        $BeforeOrder->setOrderStatus($OrderStatus);
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint('10');
        $BeforeOrder->addOrderItem($this->newOrderItem($ProductClass, 1000, 1));

        // 編集後の受注
        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($OrderStatus);
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint('20');
        $AfterOrder->addOrderItem($this->newOrderItem($ProductClass, 1000, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext($BeforeOrder, $Customer);

        $purchaseFlow->validate($AfterOrder, $context);
        $purchaseFlow->prepare($AfterOrder, $context);
        $purchaseFlow->commit($AfterOrder, $context);

        if ($isChange) {
            $this->assertSame('90', $Customer->getPoint());
        } else {
            $this->assertSame('100', $Customer->getPoint());
        }
    }

    public static function usePointEachOrderStatusProvider(): \Iterator
    {
        yield [OrderStatus::NEW, true];
        yield [OrderStatus::PAID, true];
        yield [OrderStatus::IN_PROGRESS, true];
        yield [OrderStatus::CANCEL, false];
        yield [OrderStatus::DELIVERED, true];
        yield [OrderStatus::RETURNED, false];
    }

    private function newOrderItem($ProductClass, $price, $quantity)
    {
        $OrderItem = new OrderItem();
        $OrderItem->setProductClass($ProductClass);
        $OrderItem->setPrice((string) $price);
        $OrderItem->setQuantity($quantity);

        return $OrderItem;
    }

    /**
     * 利用ポイントの変更と同時に注文取消し・返品へ変更した場合.
     *
     * ステータスの変更時に編集後の利用ポイントの全額が返還されるため, その前に編集前との差が反映されていること.
     *
     * @param int $afterStatusId 編集後の受注ステータス
     * @param string $afterUsePoint 編集後の利用ポイント (編集前は 10)
     * @param string|null $expected 期待する会員のポイント (編集前は 100). null の場合はエラー
     *
     * @throws PurchaseException
     */
    #[DataProvider(methodName: 'usePointWithRollbackStatusProvider')]
    public function testUsePointWithRollbackStatus(int $beforeStatusId, int $afterStatusId, string $afterUsePoint, ?string $expected): void
    {
        $Customer = new Customer();
        $Customer->setPoint('100');

        $BeforeOrder = new Order();
        $BeforeOrder->setOrderStatus($this->OrderStatusRepository->find($beforeStatusId));
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint('10');

        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($this->OrderStatusRepository->find($afterStatusId));
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint($afterUsePoint);

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderValidator($this->processor);
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext($BeforeOrder, $Customer);
        $result = $purchaseFlow->validate($AfterOrder, $context);
        $this->assertSame(null === $expected, $result->hasError());
        if (null === $expected) {
            return;
        }

        $purchaseFlow->prepare($AfterOrder, $context);
        $purchaseFlow->commit($AfterOrder, $context);
        // OrderStateMachine::rollbackUsePoint() と同じ処理
        $this->pointProcessor->rollback($AfterOrder, new PurchaseContext());

        $this->assertSame($expected, $Customer->getPoint());
    }

    /**
     * @return \Iterator<string, array{int, int, string, string|null}>
     */
    public static function usePointWithRollbackStatusProvider(): \Iterator
    {
        // 編集前に減算済みの 10 ポイントだけが戻り, 110 になる
        yield '取消し・変更なし' => [OrderStatus::NEW, OrderStatus::CANCEL, '10', '110'];
        yield '取消し・増やす' => [OrderStatus::NEW, OrderStatus::CANCEL, '60', '110'];
        yield '取消し・減らす' => [OrderStatus::PAID, OrderStatus::CANCEL, '0', '110'];
        yield '取消し・所有ポイントを超える' => [OrderStatus::IN_PROGRESS, OrderStatus::CANCEL, '1000', null];
        yield '返品・増やす' => [OrderStatus::DELIVERED, OrderStatus::RETURNED, '60', '110'];
        yield '返品・減らす' => [OrderStatus::DELIVERED, OrderStatus::RETURNED, '0', '110'];
        yield '返品・所有ポイントを超える' => [OrderStatus::DELIVERED, OrderStatus::RETURNED, '1000', null];
    }

    /**
     * 利用ポイントの変更と同時に, 注文取消し・返品から元のステータスへ戻した場合.
     *
     * ステータスの変更時に編集後の利用ポイントの全額が減算されるため, 編集前との差を重ねて減算しないこと.
     *
     * @param int $afterStatusId 編集後の受注ステータス
     * @param string $afterUsePoint 編集後の利用ポイント (編集前は 10)
     * @param string|null $expected 期待する会員のポイント (編集前は 100). null の場合はエラー
     *
     * @throws PurchaseException
     */
    #[DataProvider(methodName: 'usePointWithReactivatedStatusProvider')]
    public function testUsePointWithReactivatedStatus(int $beforeStatusId, int $afterStatusId, string $afterUsePoint, ?string $expected): void
    {
        $Customer = new Customer();
        $Customer->setPoint('100');

        $BeforeOrder = new Order();
        $BeforeOrder->setOrderStatus($this->OrderStatusRepository->find($beforeStatusId));
        $BeforeOrder->setCustomer($Customer);
        $BeforeOrder->setUsePoint('10');

        $AfterOrder = new Order();
        $AfterOrder->setOrderStatus($this->OrderStatusRepository->find($afterStatusId));
        $AfterOrder->setCustomer($Customer);
        $AfterOrder->setUsePoint($afterUsePoint);

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderValidator($this->processor);
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext($BeforeOrder, $Customer);
        $result = $purchaseFlow->validate($AfterOrder, $context);
        $this->assertSame(null === $expected, $result->hasError());
        if (null === $expected) {
            return;
        }

        $purchaseFlow->prepare($AfterOrder, $context);
        $purchaseFlow->commit($AfterOrder, $context);
        // OrderStateMachine::commitUsePoint() と同じ処理
        $this->pointProcessor->prepare($AfterOrder, new PurchaseContext());

        $this->assertSame($expected, $Customer->getPoint());
    }

    /**
     * @return \Iterator<string, array{int, int, string, string|null}>
     */
    public static function usePointWithReactivatedStatusProvider(): \Iterator
    {
        yield '取消しから戻す・変更なし' => [OrderStatus::CANCEL, OrderStatus::IN_PROGRESS, '10', '90'];
        yield '取消しから戻す・増やす' => [OrderStatus::CANCEL, OrderStatus::IN_PROGRESS, '60', '40'];
        yield '取消しから戻す・減らす' => [OrderStatus::CANCEL, OrderStatus::IN_PROGRESS, '0', '100'];
        // 編集前との差 (95) は所有ポイントに収まるが, 減算されるのは全額 (105)
        yield '取消しから戻す・全額が所有ポイントを超える' => [OrderStatus::CANCEL, OrderStatus::IN_PROGRESS, '105', null];
        yield '返品から戻す・増やす' => [OrderStatus::RETURNED, OrderStatus::DELIVERED, '60', '40'];
        yield '返品から戻す・減らす' => [OrderStatus::RETURNED, OrderStatus::DELIVERED, '0', '100'];
    }
}
