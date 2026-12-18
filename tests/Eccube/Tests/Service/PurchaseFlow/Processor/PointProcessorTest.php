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

use Eccube\Entity\BaseInfo;
use Eccube\Entity\Customer;
use Eccube\Entity\Master\OrderItemType;
use Eccube\Entity\Master\TaxDisplayType;
use Eccube\Entity\Master\TaxType;
use Eccube\Entity\Order;
use Eccube\Entity\OrderItem;
use Eccube\Service\PurchaseFlow\Processor\AddPointProcessor;
use Eccube\Service\PurchaseFlow\Processor\PointProcessor;
use Eccube\Service\PurchaseFlow\ProcessResult;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseException;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Eccube\Tests\EccubeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

final class PointProcessorTest extends EccubeTestCase
{
    private ?PointProcessor $processor = null;

    private ?AddPointProcessor $addPointProcessor = null;

    private ?BaseInfo $BaseInfo = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = static::getContainer()->get(PointProcessor::class);
        $this->addPointProcessor = static::getContainer()->get(AddPointProcessor::class);
        $this->BaseInfo = $this->entityManager->find(BaseInfo::class, 1);
    }

    #[Group(name: 'decimal')]
    public function testUsePointA()
    {
        $Customer = new Customer();
        $Customer->setPoint('1000');
        $Order = new Order();
        $Order->setTotal(1000);
        $Order->setCustomer($Customer);
        $Order->setUsePoint('100');
        $this->processor->removeDiscountItem($Order, new PurchaseContext(null, $Customer));
        $this->processor->addDiscountItem($Order, new PurchaseContext(null, $Customer));

        /** @var OrderItem $OrderItem */
        $OrderItem = $Order->getOrderItems()->filter(
            fn (OrderItem $OrderItem) => $OrderItem->isPoint()
        )->first();

        $this->assertNotNull($OrderItem);
        $this->assertSame('-100', $OrderItem->getPrice());
    }

    /**
     * @param $usePoint int 利用ポイント
     * @param $customerPoint int 保有ポイント
     * @param $isError boolean エラーかどうか
     */
    #[DataProvider(methodName: 'usePointOverCustomerPointProvider')]
    public function testUsePointOverCustomerPointShoppingFlow($usePoint, $customerPoint, $isError)
    {
        $Customer = new Customer();
        $Customer->setPoint((string) $customerPoint);

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setTotal(1000);
        $Order->setCustomer($Customer);
        $Order->setUsePoint((string) $usePoint);
        $Order->addOrderItem($this->newOrderItem($ProductClass, 1000, 1));

        $context = new PurchaseContext(null, $Customer);
        $context->setFlowType(PurchaseContext::SHOPPING_FLOW);
        $this->processor->removeDiscountItem($Order, $context);
        $result = $this->processor->addDiscountItem($Order, $context);

        if ($isError) {
            $this->assertEquals($isError, $result->isWarning());
            $this->assertSame('利用ポイントが所有ポイントを上回っています。', $result->getMessage());
        } else {
            $this->assertNotInstanceOf(ProcessResult::class, $result);
        }
    }

    public static function usePointOverCustomerPointProvider(): \Iterator
    {
        yield [0, 0, false];
        yield [0, 10, false];
        yield [10, 0, true];
        yield [10, 9, true];
        yield [10, 10, false];
        yield [10, 11, false];
    }

    /**
     * @param $usePoint int 利用ポイント
     * @param $isError boolean エラーかどうか
     */
    #[DataProvider(methodName: 'usePointOverPriceProvider')]
    #[Group(name: 'decimal')]
    public function testUsePointOverPrice($usePoint, $isError)
    {
        $price = 100; // 商品の値段

        $Customer = new Customer();
        $Customer->setPoint('10000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setTotal(100);
        $Order->setCustomer($Customer);
        $Order->setUsePoint((string) $usePoint);
        $Order->addOrderItem($this->newOrderItem($ProductClass, $price, 1));

        $context = new PurchaseContext(null, $Customer);
        $context->setFlowType(PurchaseContext::ORDER_FLOW);
        $this->processor->removeDiscountItem($Order, $context);
        $result = $this->processor->addDiscountItem($Order, $context);

        if ($isError) {
            $this->assertEquals($isError, $result->isError());
            $this->assertSame('利用ポイントがお支払い金額を上回っています。', $result->getMessage());
            $this->assertEquals($usePoint, $Order->getUsePoint());
        } else {
            $this->assertNotInstanceOf(ProcessResult::class, $result);
            $this->assertEquals($usePoint, $Order->getUsePoint());
        }
    }

    /**
     * @param string $usePoint  利用ポイント
     * @param bool $isError エラーかどうか
     */
    #[DataProvider(methodName: 'usePointOverPriceProvider')]
    #[Group(name: 'decimal')]
    public function testUsePointOverPriceShoppingFlow($usePoint, $isError)
    {
        $price = '100'; // 商品の値段

        $Customer = new Customer();
        $Customer->setPoint('10000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setTotal('100');
        $Order->setCustomer($Customer);
        $Order->setUsePoint((string) $usePoint);
        $Order->addOrderItem($this->newOrderItem($ProductClass, $price, 1));

        $context = new PurchaseContext(null, $Customer);
        $context->setFlowType(PurchaseContext::SHOPPING_FLOW);
        $this->processor->removeDiscountItem($Order, $context);
        $result = $this->processor->addDiscountItem($Order, $context);

        if ($isError) {
            $this->assertEquals($isError, $result->isWarning());
            $this->assertSame('利用ポイントがお支払い金額を上回っています。', $result->getMessage());
            $this->assertSame($price, $Order->getUsePoint());
        } else {
            $this->assertNotInstanceOf(ProcessResult::class, $result);
            $this->assertSame($usePoint, $Order->getUsePoint());
        }
    }

    public static function usePointOverPriceProvider(): \Iterator
    {
        yield ['0', false];
        yield ['99', false];
        yield ['100', false];
        yield ['101', true];
    }

    /**
     * @throws PurchaseException
     */
    #[Group(name: 'decimal')]
    public function testReduceCustomerPoint()
    {
        $Customer = new Customer();
        $Customer->setPoint('100');

        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->setUsePoint('10');
        $Order->addOrderItem($this->newOrderItem($ProductClass, 100, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext(null, $Customer);
        $purchaseFlow->validate($Order, $context);
        $purchaseFlow->prepare($Order, $context);
        $purchaseFlow->commit($Order, $context);

        $this->assertSame('90', $Customer->getPoint());
    }

    /**
     * @param string $price 商品の値段
     * @param string $usePoint 利用ポイント
     * @param string $addPoint 期待する付与ポイント
     */
    #[DataProvider(methodName: 'useAddPointProvider')]
    #[Group(name: 'decimal')]
    public function testAddPoint($price, $usePoint, $addPoint)
    {
        $Customer = new Customer();
        $Customer->setPoint('1000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->setUsePoint((string) $usePoint);
        $Order->addOrderItem($this->newOrderItem($ProductClass, $price, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addDiscountProcessor($this->processor);
        $purchaseFlow->addItemHolderPostValidator($this->addPointProcessor);

        $context = new PurchaseContext(null, $Customer);
        $purchaseFlow->validate($Order, $context);

        $this->assertSame($addPoint, $Order->getAddPoint());
    }

    public static function useAddPointProvider(): \Iterator
    {
        yield ['200', '0', '2'];
        yield ['200', '100', '1'];
        yield ['200', '200', '0'];
        yield ['1000', '0', '10'];
        yield ['1000', '100', '9'];
        yield ['1000', '200', '8'];
    }

    /**
     * 1 個あたりのポイントを丸めてから数量を掛ける.
     *
     * 数量を掛けてから丸めると, 1 個あたりのポイントに端数が出る場合に結果が変わる.
     *
     * @param string $price 商品の値段
     * @param string $quantity 数量
     * @param string $addPoint 期待する付与ポイント
     */
    #[DataProvider(methodName: 'addPointPerUnitRoundingProvider')]
    #[Group(name: 'decimal')]
    public function testAddPointRoundsPerUnit(string $price, string $quantity, string $addPoint): void
    {
        $this->BaseInfo->setBasicPointRate('1');

        $Customer = new Customer();
        $Customer->setPoint('0');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->setUsePoint('0');
        $Order->addOrderItem($this->newOrderItem($ProductClass, $price, $quantity));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderPostValidator($this->addPointProcessor);
        $purchaseFlow->validate($Order, new PurchaseContext(null, $Customer));

        $this->assertSame($addPoint, $Order->getAddPoint());
    }

    public static function addPointPerUnitRoundingProvider(): \Iterator
    {
        // round(150 * 0.01) * 3 = 2 * 3 (round(150 * 0.01 * 3) = round(4.5) = 5 ではない)
        yield ['150', '3', '6'];
        // round(149 * 0.01) * 3 = 1 * 3 (round(4.47) = 4 ではない)
        yield ['149', '3', '3'];
        yield ['155', '3', '6'];
        yield ['1250', '1', '13'];
        // 小数を含む価格: round(10.99 * 0.01) * 100 = 0
        yield ['10.99', '100', '0'];
        // round(149.99 * 0.01) * 2 = 1 * 2
        yield ['149.99', '2', '2'];
        // 1 個あたりのポイントが 1e14 以上でも指数表記にならない: round(10000000000000000 * 0.01) * 数量
        yield ['10000000000000000', '0', '0'];
        yield ['10000000000000000', '2', '200000000000000'];
    }

    /**
     * 小数を含む通貨で, 利用ポイントが支払い金額を 1 未満の差で上回る場合もエラーにする.
     */
    #[Group(name: 'decimal')]
    public function testUsePointOverDecimalPrice(): void
    {
        $Customer = new Customer();
        $Customer->setPoint('10000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setTotal('99.50');
        $Order->setCustomer($Customer);
        $Order->setUsePoint('100');
        $Order->addOrderItem($this->newOrderItem($ProductClass, '99.50', 1));

        $context = new PurchaseContext(null, $Customer);
        $context->setFlowType(PurchaseContext::ORDER_FLOW);
        $this->processor->removeDiscountItem($Order, $context);
        $result = $this->processor->addDiscountItem($Order, $context);

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->isError());
        $this->assertSame('利用ポイントがお支払い金額を上回っています。', $result->getMessage());
    }

    /**
     * @param $price int 商品の値段
     * @param $deliveryFee int
     * @param $addPoint int 期待する付与ポイント
     */
    #[DataProvider(methodName: 'useAddPointExcludeShippingFeeProvider')]
    #[Group(name: 'decimal')]
    public function testAddPointExcludeShippingFee($price, $deliveryFee, $addPoint)
    {
        $Customer = new Customer();
        $Customer->setPoint('1000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->setUsePoint('0');
        $Order->addOrderItem($this->newOrderItem($ProductClass, $price, 1));
        // add shipping fee
        $DeliveryFeeType = $this->entityManager
            ->find(OrderItemType::class, OrderItemType::DELIVERY_FEE);
        $TaxInclude = $this->entityManager
            ->find(TaxDisplayType::class, TaxDisplayType::INCLUDED);
        $Taxation = $this->entityManager
            ->find(TaxType::class, TaxType::TAXATION);
        $OrderItem = new OrderItem();
        $this->assertInstanceOf(OrderItemType::class, $DeliveryFeeType);
        $this->assertInstanceOf(TaxDisplayType::class, $TaxInclude);
        $this->assertInstanceOf(TaxType::class, $Taxation);
        $OrderItem->setProductName($DeliveryFeeType->getName())
            ->setPrice((string) $deliveryFee)
            ->setQuantity(1)
            ->setOrderItemType($DeliveryFeeType)
            ->setOrder($Order)
            ->setTaxDisplayType($TaxInclude)
            ->setTaxType($Taxation);
        $Order->addOrderItem($OrderItem);

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderPostValidator($this->addPointProcessor);

        $context = new PurchaseContext(null, $Customer);
        $purchaseFlow->validate($Order, $context);

        $this->assertSame((string) $addPoint, $Order->getAddPoint());
    }

    public static function useAddPointExcludeShippingFeeProvider(): \Iterator
    {
        yield [200, 200, 2];
        yield [400, 0, 4];
        yield [100, 20000, 1];
    }

    /**
     * ポイント換算レートのテスト
     *
     * @param $pointConversionRate int 商品の値段
     *
     * @throws PurchaseException
     */
    #[DataProvider(methodName: 'pointConversionRateProvider')]
    #[Group(name: 'decimal')]
    public function testPointConversionRate($pointConversionRate)
    {
        $productPrice = 1000;
        $usePoint = 10;

        $this->BaseInfo->setPointConversionRate((string) $pointConversionRate);

        $Customer = new Customer();
        $Customer->setPoint('1000');

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->setUsePoint((string) $usePoint);
        $Order->addOrderItem($this->newOrderItem($ProductClass, $productPrice, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addDiscountProcessor($this->processor);
        $purchaseFlow->addPurchaseProcessor($this->processor);

        $context = new PurchaseContext(null, $Customer);
        $purchaseFlow->validate($Order, $context);
        $purchaseFlow->prepare($Order, $context);
        $purchaseFlow->commit($Order, $context);

        /** @var OrderItem $OrderItem */
        $OrderItem = $Order->getOrderItems()->filter(
            fn (OrderItem $OrderItem) => $OrderItem->isPoint()
        )->first();

        $discountPrice = $usePoint * $pointConversionRate * -1;
        $this->assertEquals($discountPrice, $OrderItem->getPrice());
        $this->assertEquals($productPrice + $discountPrice, $Order->getTotal());
    }

    public static function pointConversionRateProvider(): \Iterator
    {
        yield [1];
        yield [2];
        yield [5];
    }

    /**
     * ポイント付与率のテスト
     *
     * @param $basicPointRate int 商品の値段
     */
    #[DataProvider(methodName: 'basicPointRateProvider')]
    #[Group(name: 'decimal')]
    public function testBasicPointRate($basicPointRate)
    {
        $ProductPrice = 1000;

        $this->BaseInfo->setBasicPointRate((string) $basicPointRate);

        $Customer = new Customer();

        /* @var ProductClass $ProductClass */
        $ProductClass = $this->createProduct('テスト', 1)->getProductClasses()[0];
        $Order = new Order();
        $Order->setCustomer($Customer);
        $Order->addOrderItem($this->newOrderItem($ProductClass, $ProductPrice, 1));

        $purchaseFlow = new PurchaseFlow();
        $purchaseFlow->addItemHolderPostValidator($this->addPointProcessor);

        $context = new PurchaseContext(null, $Customer);
        $purchaseFlow->validate($Order, $context);

        $this->assertSame((string) ($ProductPrice * $basicPointRate / 100), $Order->getAddPoint());
    }

    public static function basicPointRateProvider(): \Iterator
    {
        yield [1];
        yield [2];
        yield [10];
    }

    private function newOrderItem($ProductClass, $price, $quantity)
    {
        $OrderItem = new OrderItem();
        $OrderItem->setProductClass($ProductClass);
        $OrderItem->setPrice((string) $price);
        $OrderItem->setQuantity($quantity);
        $ProductType = $this->entityManager->getRepository(OrderItemType::class)->find(OrderItemType::PRODUCT);
        $OrderItem->setOrderItemType($ProductType);

        return $OrderItem;
    }
}
