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

namespace Eccube\Tests\Service\AgentCommerce\Acp;

use Eccube\Service\AgentCommerce\Acp\AcpMessageMapper;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Layer 1 / Layer 0: 中立メッセージ → ACP messages[] 変換と markdown raw HTML 拒否.
 */
final class AcpMessageMapperTest extends TestCase
{
    private AcpMessageMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new AcpMessageMapper();
    }

    public function testErrorMessageCarriesCodeAndResolution(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'Out of stock'),
        ]);

        $this->assertCount(1, $messages);
        $this->assertSame('error', $messages[0]['type']);
        $this->assertSame('invalid', $messages[0]['code'], 'MessageError は code が必須 (MUST)');
        $this->assertSame('recoverable', $messages[0]['resolution']);
        $this->assertSame('plain', $messages[0]['content_type']);
        $this->assertSame('Out of stock', $messages[0]['content']);
    }

    /**
     * 中立コードを ACP MessageError.code の enum へ写す (code 無しは従来どおり invalid).
     */
    public function testNeutralCodeIsMappedToAcpErrorCodeEnum(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'address', AgentCheckoutMessageCode::ADDRESS_REQUIRED),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'declined', AgentCheckoutMessageCode::PAYMENT_FAILED),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'generic', AgentCheckoutMessageCode::INVALID),
        ]);

        $this->assertSame('missing', $messages[0]['code'], 'ADDRESS_REQUIRED → ACP "missing" (required field absent)');
        $this->assertSame('payment_declined', $messages[1]['code'], 'PAYMENT_FAILED → ACP "payment_declined"');
        $this->assertSame('invalid', $messages[2]['code']);
    }

    public function testWarningCarriesCode(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, 'Limited availability'),
        ]);

        $this->assertSame('warning', $messages[0]['type']);
        $this->assertArrayHasKey('code', $messages[0], 'MessageWarning は code が必須 (MUST)');
    }

    /**
     * warning も error と同じく中立コードを ACP MessageWarning.code の enum へ写す.
     */
    public function testNeutralCodeIsMappedToAcpWarningCodeEnum(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '数量を調整しました', AgentCheckoutMessageCode::LIMITED_AVAILABILITY),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '警告'),
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, '価格が変わりました', AgentCheckoutMessageCode::PRICE_CHANGED),
        ]);

        $this->assertSame('limited_availability', $messages[0]['code'], 'LIMITED_AVAILABILITY → ACP "limited_availability"');
        $this->assertSame('limited_availability', $messages[1]['code'], 'code-less warnings default to "limited_availability"');
        $this->assertSame('price_change', $messages[2]['code'], 'PRICE_CHANGED → ACP "price_change"');
    }

    /**
     * ACP の resolution には再試行不能を表す値が無いため、retryable=false でも recoverable のまま (enum 外の値を出さない).
     */
    public function testNonRetryableErrorKeepsAcpResolutionWithinEnum(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, '決済失敗', AgentCheckoutMessageCode::PAYMENT_FAILED, false),
        ]);

        $this->assertContains($messages[0]['resolution'], ['recoverable', 'requires_buyer_input', 'requires_buyer_review']);
    }

    public function testInfoMessageHasNoCode(): void
    {
        $messages = $this->mapper->toAcpMessages([
            new AgentCheckoutMessage(AgentCheckoutMessageLevel::INFO, 'FYI'),
        ]);

        $this->assertSame('info', $messages[0]['type']);
        $this->assertArrayNotHasKey('code', $messages[0], 'MessageInfo は code 不要');
    }

    public function testHasErrorDetectsErrorMessages(): void
    {
        $withError = $this->mapper->toAcpMessages([new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, 'x')]);
        $withoutError = $this->mapper->toAcpMessages([new AgentCheckoutMessage(AgentCheckoutMessageLevel::INFO, 'x')]);

        $this->assertTrue($this->mapper->hasError($withError));
        $this->assertFalse($this->mapper->hasError($withoutError));
    }

    public function testAssertNoRawHtmlRejectsRawHtml(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // ACP MUST: markdown content は raw HTML 要素を含んではならない。
        $this->mapper->assertNoRawHtml('Please see <script>alert(1)</script>');
    }

    public function testAssertNoRawHtmlAllowsPlainMarkdown(): void
    {
        $this->mapper->assertNoRawHtml('**Bold** and [a link](https://example.com)');
        $this->expectNotToPerformAssertions();
    }

    /**
     * whitelist では取りこぼしていた任意タグ・HTML コメントも検知する (MUST: raw HTML 拒否).
     */
    #[DataProvider(methodName: 'rawHtmlProvider')]
    public function testAssertNoRawHtmlRejectsAnyTagOrComment(string $markdown): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mapper->assertNoRawHtml($markdown);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rawHtmlProvider(): iterable
    {
        yield 'paragraph tag' => ['Hello <p>world</p>'];
        yield 'heading tag' => ['<h1>Title</h1>'];
        yield 'self-closing br' => ['line<br/>break'];
        yield 'html comment' => ['before <!-- secret --> after'];
        yield 'closing tag' => ['text </span> more'];
    }

    public function testAssertNoRawHtmlAllowsAutolink(): void
    {
        // CommonMark の autolink (<scheme:...>) は raw HTML ではないため誤検知しない。
        $this->mapper->assertNoRawHtml('See <https://example.com> for details');
        $this->expectNotToPerformAssertions();
    }
}
