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

namespace Eccube\Tests\Service\AgentCommerce\Ucp;

use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;
use Eccube\Service\AgentCommerce\Ucp\UcpMessageMapper;
use PHPUnit\Framework\TestCase;

/**
 * Layer 1 (純ロジック) tests for UcpMessageMapper.
 *
 * 中立メッセージ -> UCP messages[] (type/severity/content) の変換を検証する。
 */
final class UcpMessageMapperTest extends TestCase
{
    private UcpMessageMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new UcpMessageMapper();
    }

    public function testErrorMessageCarriesRecoverableSeverity(): void
    {
        $result = $this->mapper->toUcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '在庫が不足しています'),
        ]);

        $this->assertCount(1, $result);
        $this->assertSame('error', $result[0]['type']);
        $this->assertSame('recoverable', $result[0]['severity'], 'PurchaseFlow 由来のエラーは update で再試行可能なため recoverable');
        $this->assertSame('在庫が不足しています', $result[0]['content']);
        $this->assertSame('plain', $result[0]['content_type']);
    }

    /**
     * message_error.json / message_warning.json は code を required とする (freeform 可).
     *
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_error.json#L6
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_warning.json#L6
     */
    public function testErrorAndWarningCarryCodeWithLevelDefaults(): void
    {
        $result = $this->mapper->toUcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'エラー'),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '警告'),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::INFO, '案内'),
        ]);

        $this->assertSame('invalid', $result[0]['code'], 'MUST: an error message carries a code; code-less errors default to "invalid"');
        $this->assertSame('quantity_adjusted', $result[1]['code'], 'MUST: a warning message carries a code; code-less warnings default to "quantity_adjusted"');
        $this->assertArrayNotHasKey('code', $result[2], 'info messages have no required code');
    }

    /**
     * 中立コードを UCP 仕様の標準コードへ写す (checkout-rest.md の応答例: missing + path / quantity_adjusted).
     *
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/docs/specification/checkout-rest.md
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/error_code.json
     */
    public function testNeutralCodeIsMappedToUcpStandardCode(): void
    {
        $result = $this->mapper->toUcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '住所が必要です', AgentCheckoutMessageCode::ADDRESS_REQUIRED),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '決済失敗', AgentCheckoutMessageCode::PAYMENT_FAILED),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '不正', AgentCheckoutMessageCode::INVALID),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '数量を調整しました', AgentCheckoutMessageCode::LIMITED_AVAILABILITY),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '価格が変わりました', AgentCheckoutMessageCode::PRICE_CHANGED),
        ]);

        $this->assertSame('missing', $result[0]['code'], 'a required input that is absent is reported as the standard "missing" code');
        $this->assertSame('$.fulfillment', $result[0]['path'] ?? null, 'the missing input is identified by a JSONPath');
        $this->assertSame('payment_failed', $result[1]['code'], 'payment_failed is a UCP standard error code (error_code.json examples)');
        $this->assertArrayNotHasKey('path', $result[1]);
        $this->assertSame('invalid', $result[2]['code']);
        $this->assertSame('quantity_adjusted', $result[3]['code'], 'a quantity adjusted for availability is reported as the standard "quantity_adjusted" code');
        $this->assertArrayNotHasKey('path', $result[3], 'path is omitted when the adjusted line item is not known');
        $this->assertSame('price_changed', $result[4]['code'], 'a price change is not reported as a quantity adjustment');
    }

    /**
     * 'unrecoverable': no valid resource exists to act on (message_error.json の severity).
     *
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_error.json
     */
    public function testNonRetryableErrorIsUnrecoverable(): void
    {
        $result = $this->mapper->toUcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '決済失敗 (再試行可)', AgentCheckoutMessageCode::PAYMENT_FAILED, true),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '決済失敗 (取消)', AgentCheckoutMessageCode::PAYMENT_FAILED, false),
        ]);

        $this->assertSame('recoverable', $result[0]['severity']);
        $this->assertSame('unrecoverable', $result[1]['severity'], 'MUST: an error that cannot be resolved on the same session is unrecoverable');
    }

    public function testWarningAndInfoHaveNoSeverity(): void
    {
        $result = $this->mapper->toUcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '警告'),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::INFO, '案内'),
        ]);

        $this->assertSame('warning', $result[0]['type']);
        $this->assertArrayNotHasKey('severity', $result[0]);
        $this->assertSame('info', $result[1]['type']);
        $this->assertArrayNotHasKey('severity', $result[1]);
    }

    public function testRequiresEscalationDetectsBuyerInputSeverity(): void
    {
        $this->assertFalse($this->mapper->requiresEscalation([['type' => 'error', 'severity' => 'recoverable']]));
        $this->assertTrue($this->mapper->requiresEscalation([['type' => 'error', 'severity' => 'requires_buyer_input']]));
        $this->assertTrue($this->mapper->requiresEscalation([['type' => 'error', 'severity' => 'requires_buyer_review']]));
    }
}
