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

namespace Eccube\Service\AgentCommerce\Ucp;

use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;

/**
 * 中立メッセージ ({@link AgentCheckoutMessage}) を UCP の messages[] 表現へ写す.
 *
 * UCP のビジネスロジックエラーは HTTP 200 + messages[] で表現する。各メッセージは
 * `type` (error/warning/info) を持ち、error / warning は `code` が**必須**
 * (message_error.json / message_warning.json の required)、error はさらに `severity`
 * (recoverable/requires_buyer_input/requires_buyer_review/unrecoverable) を持つ。
 *
 * `code` は生成元が付けた中立コード ({@link AgentCheckoutMessageCode}) を UCP 仕様の
 * 標準コードへ写す (ACP 側の {@link \Eccube\Service\AgentCommerce\Acp\AcpMessageMapper} と対称)。
 * 写像先は error_code.json の examples と checkout-rest.md の応答例に合わせる:
 *
 * | 中立コード | UCP code | path |
 * |---|---|---|
 * | ADDRESS_REQUIRED | `missing` | `$.fulfillment` |
 * | PAYMENT_FAILED | `payment_failed` | - |
 * | INVALID / 無し (error) | `invalid` (freeform) | - |
 * | PRICE_CHANGED (warning) | `price_changed` (freeform) | - |
 * | LIMITED_AVAILABILITY / 無し (warning) | `quantity_adjusted` | - (調整した明細を特定できないため省く) |
 *
 * error の `severity` は {@link AgentCheckoutMessage::$retryable} から決める。再試行で解消
 * できるものは `recoverable`、セッションを取り消した決済失敗などは `unrecoverable`。
 * `out_of_stock` 等のより細かい標準コードへの写像は app/Customize での拡張余地とする。
 *
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/error_code.json (standard codes in examples)
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/docs/specification/checkout-rest.md (code: "missing" + path / code: "quantity_adjusted")
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_error.json (severity: unrecoverable = no valid resource exists to act on)
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_error.json#L6 (required: type, code, content, severity)
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/shopping/types/message_warning.json#L6 (required: type, code, content)
 */
class UcpMessageMapper
{
    /**
     * 中立メッセージ群を UCP messages[] へ変換する.
     *
     * @param array<int, AgentCheckoutMessage> $messages
     *
     * @return list<array<string, mixed>>
     */
    public function toUcpMessages(array $messages): array
    {
        $result = [];
        foreach ($messages as $message) {
            $result[] = $this->toUcpMessage($message);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function toUcpMessage(AgentCheckoutMessage $message): array
    {
        $entry = [
            'type' => $message->level->value,
            'content' => $message->message,
            'content_type' => 'plain',
        ];

        // error / warning は code が必須 (message_error.json / message_warning.json の required)。
        // 生成元が code を付けていなければレベルに応じた既定値を補う。
        if ($message->level === AgentCheckoutMessageLevel::ERROR) {
            $entry['code'] = self::toUcpErrorCode($message->code);
            $path = self::pathFor($message->code);
            if ($path !== null) {
                $entry['path'] = $path;
            }
            $entry['severity'] = $message->retryable ? 'recoverable' : 'unrecoverable';
        } elseif ($message->level === AgentCheckoutMessageLevel::WARNING) {
            $entry['code'] = self::toUcpWarningCode($message->code);
        }

        return $entry;
    }

    /**
     * 中立コード → UCP の error code (標準コード優先・該当が無ければ freeform).
     */
    private static function toUcpErrorCode(?AgentCheckoutMessageCode $code): string
    {
        return match ($code) {
            AgentCheckoutMessageCode::ADDRESS_REQUIRED => 'missing',
            AgentCheckoutMessageCode::PAYMENT_FAILED => 'payment_failed',
            default => 'invalid',
        };
    }

    /**
     * 中立コード → UCP の warning code.
     */
    private static function toUcpWarningCode(?AgentCheckoutMessageCode $code): string
    {
        return match ($code) {
            AgentCheckoutMessageCode::LIMITED_AVAILABILITY => 'quantity_adjusted',
            AgentCheckoutMessageCode::PRICE_CHANGED => 'price_changed',
            // warning 系の中立コードが増えたらここへ写像を足す。
            default => 'quantity_adjusted',
        };
    }

    /**
     * 問題のある入力を指す JSONPath. 特定できないコードは null (path を出さない).
     */
    private static function pathFor(?AgentCheckoutMessageCode $code): ?string
    {
        return match ($code) {
            AgentCheckoutMessageCode::ADDRESS_REQUIRED => '$.fulfillment',
            default => null,
        };
    }

    /**
     * メッセージ群が requires_buyer_input/review 相当のエスカレーションを要するか.
     *
     * 標準では recoverable のみ生成するため常に false。エスカレーション (requires_escalation)
     * 判定の拡張余地として seam を用意する。
     *
     * @param list<array<string, mixed>> $ucpMessages
     */
    public function requiresEscalation(array $ucpMessages): bool
    {
        foreach ($ucpMessages as $message) {
            $severity = $message['severity'] ?? null;
            if ($severity === 'requires_buyer_input' || $severity === 'requires_buyer_review') {
                return true;
            }
        }

        return false;
    }
}
