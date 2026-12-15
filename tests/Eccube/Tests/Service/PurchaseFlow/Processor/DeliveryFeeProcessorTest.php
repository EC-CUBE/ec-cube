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
use Eccube\Entity\DeliveryFee;
use Eccube\Entity\Order;
use Eccube\Entity\OrderItem;
use Eccube\Entity\Product;
use Eccube\Entity\ProductClass;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Service\PurchaseFlow\Processor\DeliveryFeePreprocessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Tests\EccubeTestCase;
use Eccube\Tests\Fixture\Generator;

final class DeliveryFeeProcessorTest extends EccubeTestCase
{
    protected ?BaseInfoRepository $BaseInfoRepository = null;
    protected ?Product $Product = null;

    protected ?ProductClass $ProductClass = null;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->BaseInfoRepository = $this->entityManager->getRepository(BaseInfo::class);
        $this->Product = $this->createProduct('テスト商品', 1);
        $this->ProductClass = $this->Product->getProductClasses()[0];
    }

    public function testProcess()
    {
        $processor = static::getContainer()->get(DeliveryFeePreprocessor::class);
        $Order = $this->createOrder($this->createCustomer());
        /*
         * @var OrderItem
         */
        foreach ($Order->getOrderItems() as $OrderItem) {
            if ($OrderItem->isDeliveryFee()) {
                $Order->getOrderItems()->removeElement($OrderItem);
            }
        }
        $processor->process($Order, new PurchaseContext());
        $this->assertNotEmpty($this->getDeliveryFees($Order));
    }

    public function testProcessWithDeliveryFeePerProduct()
    {
        $BaseInfo = $this->BaseInfoRepository->get();
        $BaseInfo->setOptionProductDeliveryFee(true);
        $this->entityManager->persist($BaseInfo);
        $this->entityManager->flush($BaseInfo);
        $deliveryFee = 10000;
        $this->ProductClass->setDeliveryFee((string) $deliveryFee);
        $this->entityManager->persist($this->ProductClass);
        $this->entityManager->flush($this->ProductClass);

        $processor = static::getContainer()->get(DeliveryFeePreprocessor::class);
        /** @var Order $Order */
        $Order = static::getContainer()->get(Generator::class)->createOrder($this->createCustomer(), [$this->ProductClass]);

        $quantity = 0;
        foreach ($Order->getOrderItems() as $orderItem) {
            if (!$orderItem->isProduct()) {
                continue;
            }
            $quantity += $orderItem->getQuantity();
        }

        /** @var OrderItem $DeliveryFee */
        $DeliveryFee = current($this->getDeliveryFees($Order));
        $deliveryOriginal = $DeliveryFee->getTotalPrice();

        foreach ($Order->getOrderItems() as $OrderItem) {
            if ($OrderItem->isDeliveryFee()) {
                $Order->getOrderItems()->removeElement($OrderItem);
            }
        }

        $processor->process($Order, new PurchaseContext());

        /** @var OrderItem $DeliveryFee */
        $DeliveryFee = current($this->getDeliveryFees($Order));
        $this->assertEquals($deliveryFee * $quantity + $deliveryOriginal, $DeliveryFee->getTotalPrice());
    }

    /**
     * 小数を含む商品ごとの送料を切り捨てずに送料明細へ加算する.
     */
    public function testProcessWithDecimalDeliveryFeePerProduct(): void
    {
        $BaseInfo = $this->BaseInfoRepository->get();
        $BaseInfo->setOptionProductDeliveryFee(true);
        $this->entityManager->flush($BaseInfo);
        $this->ProductClass->setDeliveryFee('10.55');
        $this->entityManager->flush($this->ProductClass);

        $processor = static::getContainer()->get(DeliveryFeePreprocessor::class);
        /** @var Order $Order */
        $Order = static::getContainer()->get(Generator::class)->createOrder($this->createCustomer(), [$this->ProductClass]);

        $quantity = '0';
        foreach ($Order->getProductOrderItems() as $OrderItem) {
            $quantity = bcadd($quantity, $OrderItem->getQuantity(), 0);
        }

        $Shipping = $Order->getShippings()->first();
        $DeliveryFeeEntity = $this->entityManager->getRepository(DeliveryFee::class)->findOneBy([
            'Delivery' => $Shipping->getDelivery(),
            'Pref' => $Shipping->getPref(),
        ]);
        $fee = $DeliveryFeeEntity ? $DeliveryFeeEntity->getFee() : '0';

        foreach ($Order->getOrderItems() as $OrderItem) {
            if ($OrderItem->isDeliveryFee()) {
                $Order->getOrderItems()->removeElement($OrderItem);
            }
        }

        $processor->process($Order, new PurchaseContext());

        /** @var OrderItem $DeliveryFee */
        $DeliveryFee = current($this->getDeliveryFees($Order));
        $this->assertSame(bcadd($fee, bcmul('10.55', $quantity, 2), 2), $DeliveryFee->getPrice());
    }

    private function getDeliveryFees(Order $Order)
    {
        return array_filter($Order->getOrderItems()->toArray(), fn ($OrderItem) => $OrderItem->isDeliveryFee());
    }
}
