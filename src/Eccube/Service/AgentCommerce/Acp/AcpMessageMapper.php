<?php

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

namespace Eccube\Service\AgentCommerce\Acp;

use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;

/**
 * 中立メッセージ ({@link AgentCheckoutMessage}) を ACP の messages[] 表現へ写す.
 *
 * ACP のビジネスロジックエラー (在庫切れ・決済拒否等) は **HTTP 200 + messages[]** で表現する
 * (プロトコル系エラーは 4xx/5xx + flat Error)。各メッセージは type (error/warning/info)、
 * error/warning は `code` (enum) が必須、`content_type` (plain/markdown) と `content` を持つ。
 *
 * PurchaseFlow 由来のメッセージは自由文のため、標準では error を `code: "invalid"` /
 * `resolution: "recoverable"` (update で再試行可能) として写し、content_type は `plain`。
 * `out_of_stock` 等の構造化コード付与は app/Customize の拡張余地とする。
 *
 * content_type が `markdown` の場合、ACP 仕様は CommonMark 0.31.2 準拠かつ **raw HTML 禁止 (MUST)**。
 * 本マッパーは plain のみ生成するが、markdown を注入する Customize 向けに {@link assertNoRawHtml()} を提供する。
 *
 * @see https://github.com/agentic-commerce-protocol/agentic-commerce-protocol ACP openapi.agentic_checkout.yaml (MessageError/Warning/Info)
 * @see https://github.com/agentic-commerce-protocol/agentic-commerce-protocol ACP rfc.agentic_checkout.md §5.1 (markdown / raw HTML 禁止)
 */
class AcpMessageMapper
{
    /**
     * raw HTML 要素・HTML コメント (ACP は markdown content での出力を禁止).
     *
     * 任意のタグ名 (`<p>`/`<h1>`/`</div>`/`<br/>` 等) と HTML コメント (`<!-- -->`) を検知する。
     * CommonMark の autolink (`<https://example.com>` 等。タグ名の直後が `:` になる) は raw HTML ではないため
     * 誤検知しない (タグ名直後を `空白`/`>`/`/>` に限定)。
     */
    private const RAW_HTML_PATTERN = '/<!--|<\/?[a-z][a-z0-9-]*(?:\s|\/?>)/i';

    /**
     * 中立メッセージ群を ACP messages[] へ変換する.
     *
     * @param array<int, AgentCheckoutMessage> $messages
     *
     * @return list<array<string, mixed>>
     */
    public function toAcpMessages(array $messages): array
    {
        $result = [];
        foreach ($messages as $message) {
            $result[] = $this->toAcpMessage($message);
        }

        return $result;
    }

    /**
     * メッセージ群にエラーが含まれるか (status を not_ready_for_payment へ落とす判定に使う).
     *
     * @param list<array<string, mixed>> $acpMessages
     */
    public function hasError(array $acpMessages): bool
    {
        foreach ($acpMessages as $message) {
            if (($message['type'] ?? null) === 'error') {
                return true;
            }
        }

        return false;
    }

    /**
     * markdown content に raw HTML が含まれていれば例外を投げる (ACP MUST: 受信 markdown の raw HTML 拒否).
     *
     * @throws \InvalidArgumentException raw HTML 要素を含む場合
     */
    public function assertNoRawHtml(string $markdown): void
    {
        if (preg_match(self::RAW_HTML_PATTERN, $markdown) === 1) {
            throw new \InvalidArgumentException('Markdown content must not contain raw HTML elements.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toAcpMessage(AgentCheckoutMessage $message): array
    {
        $entry = [
            'type' => $message->level->value,
            'content_type' => 'plain',
            'content' => $message->message,
        ];

        // error/warning は code が必須 (MessageError / MessageWarning の enum)。生成元の中立コードを
        // ACP の語彙へ写し、無ければ汎用値 (error: invalid / warning: limited_availability) を付す。
        // update での再入力 (住所・数量変更等) で解消し得るため resolution は recoverable。
        if ($message->level === AgentCheckoutMessageLevel::ERROR) {
            $entry['code'] = self::toAcpErrorCode($message->code);
            $entry['resolution'] = 'recoverable';
        } elseif ($message->level === AgentCheckoutMessageLevel::WARNING) {
            $entry['code'] = self::toAcpWarningCode($message->code);
        }

        return $entry;
    }

    /**
     * 中立コード → ACP MessageError.code (enum: missing / invalid / out_of_stock / payment_declined / ...).
     */
    private static function toAcpErrorCode(?AgentCheckoutMessageCode $code): string
    {
        return match ($code) {
            AgentCheckoutMessageCode::ADDRESS_REQUIRED => 'missing',
            AgentCheckoutMessageCode::PAYMENT_FAILED => 'payment_declined',
            default => 'invalid',
        };
    }

    /**
     * 中立コード → ACP MessageWarning.code (enum: low_stock / shipping_delay / limited_availability / ...).
     */
    private static function toAcpWarningCode(?AgentCheckoutMessageCode $code): string
    {
        return match ($code) {
            AgentCheckoutMessageCode::LIMITED_AVAILABILITY => 'limited_availability',
            AgentCheckoutMessageCode::PRICE_CHANGED => 'price_change',
            // warning 系の中立コードが増えたらここへ写像を足す (enum に無い値は出せない)。
            default => 'limited_availability',
        };
    }
}
