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

namespace Eccube\Tests\Web\AgentCommerce;

/**
 * UCP checkout の create / update リクエストボディを組み立てる.
 *
 * UcpCheckoutControllerTest と UcpCheckoutSchemaContractTest で共有し、
 * リクエスト形式 (buyer / fulfillment.destinations) の変更を 1 箇所で追随できるようにする.
 */
trait UcpCheckoutPayloadTrait
{
    /**
     * @param bool $withAddress false なら fulfillment を省き、住所未確定 (status=incomplete) のセッションにする
     *
     * @return array<string, mixed>
     */
    private function createPayload(int $productClassId, bool $withAddress = true, int $quantity = 1): array
    {
        $payload = [
            'currency' => 'JPY',
            'line_items' => [['item' => ['id' => (string) $productClassId], 'quantity' => $quantity]],
            'buyer' => ['first_name' => '太郎', 'last_name' => '山田', 'email' => 'ucp-agent@example.com', 'phone_number' => '0612345678'],
        ];

        if ($withAddress) {
            $payload['fulfillment'] = [
                'destinations' => [[
                    'id' => 'dest-1',
                    'last_name' => '山田',
                    'first_name' => '太郎',
                    'postal_code' => '5300001',
                    'address_region' => '大阪府',
                    'address_locality' => '大阪市北区',
                    'street_address' => '梅田1-1-1',
                    'phone_number' => '0612345678',
                ]],
            ];
        }

        return $payload;
    }
}
