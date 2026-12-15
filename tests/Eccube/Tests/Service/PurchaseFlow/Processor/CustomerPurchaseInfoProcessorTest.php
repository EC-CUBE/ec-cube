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

use Eccube\Service\PurchaseFlow\Processor\CustomerPurchaseInfoProcessor;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseException;
use Eccube\Tests\EccubeTestCase;

final class CustomerPurchaseInfoProcessorTest extends EccubeTestCase
{
    /**
     * @throws PurchaseException
     */
    public function testCommit()
    {
        $Customer = $this->createCustomer();
        $OriginCustomer = clone $Customer;

        $Order = $this->createOrder($Customer);

        $processor = new CustomerPurchaseInfoProcessor();
        $processor->commit($Order, new PurchaseContext(null, $Customer));

        $this->assertInstanceOf(\DateTime::class, $Customer->getFirstBuyDate());
        $this->assertGreaterThan($OriginCustomer->getLastBuyDate(), $Customer->getLastBuyDate());
        $this->assertGreaterThan($OriginCustomer->getBuyTimes(), $Customer->getBuyTimes());
        $this->assertGreaterThan($OriginCustomer->getBuyTotal(), $Customer->getBuyTotal());
    }

    /**
     * 小数を含む通貨で, 累計購入金額の小数を切り捨てない.
     *
     * @throws PurchaseException
     */
    public function testCommitKeepsDecimalBuyTotal(): void
    {
        $Customer = $this->createCustomer();
        $Customer->setBuyTotal('100.25');

        $Order = $this->createOrder($Customer);
        $Order->setTotal('10.50');

        $processor = new CustomerPurchaseInfoProcessor();
        $processor->commit($Order, new PurchaseContext(null, $Customer));

        $this->assertSame('110.75', $Customer->getBuyTotal());
    }
}
