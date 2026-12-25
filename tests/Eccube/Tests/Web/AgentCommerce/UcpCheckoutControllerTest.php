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

use Eccube\Entity\CheckoutSession;
use Eccube\Entity\Master\CheckoutSessionStatus;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Entity\ProductClass;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Service\AgentCommerce\Payment\AgentCheckoutPaymentHandlerRegistry;
use Eccube\Service\AgentCommerce\Payment\PaymentOutcome;
use Eccube\Service\AgentCommerce\Payment\UcpPaymentHandlerInterface;
use Eccube\Tests\EccubeTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Layer 2 (エンドポイント単体) tests for UcpCheckoutController.
 *
 * UCP checkout の 5 エンドポイントを HTTP レベルで検証する。create→get→complete のハッピーパス、
 * 住所未確定の incomplete、他セッション遮断 (404)、Idempotency-Key リプレイ、cancel を確認する。
 *
 * @see https://github.com/EC-CUBE/ec-cube/issues/6574
 * @see https://github.com/Universal-Commerce-Protocol/ucp UCP checkout-rest.md (v2026-04-08)
 */
final class UcpCheckoutControllerTest extends EccubeTestCase
{
    /** 契約違反ハンドラの handler_id (匿名クラスから参照するため public)。 */
    public const THROWING_HANDLER_ID = 'test.ucp.throwing';

    protected function setUp(): void
    {
        parent::setUp();

        $baseInfo = self::getContainer()->get(BaseInfoRepository::class)->get();
        $baseInfo->setUcpCheckoutEnabled(true);
        $this->entityManager->flush();
    }

    private function createPurchasableProductClass(string $stock = '100'): ProductClass
    {
        $Product = $this->createProduct('UCP チェックアウトテスト商品', 1);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()[0];
        $ProductClass->setStock($stock);
        $ProductClass->setStockUnlimited(false);
        $this->entityManager->flush();

        return $ProductClass;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function postJson(string $uri, array $body, string $method = 'POST', array $server = []): array
    {
        $this->client->request($method, $uri, [], [], array_merge(['CONTENT_TYPE' => 'application/json'], $server), (string) json_encode($body));
        $response = $this->client->getResponse();

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getContent(), true);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(int $productClassId, bool $withAddress = true): array
    {
        $payload = [
            'currency' => 'JPY',
            'line_items' => [['item' => ['id' => (string) $productClassId], 'quantity' => 1]],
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

    public function testCreateGetCompleteHappyPath(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');

        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), 'create は 201 を返す');
        $this->assertSame('2026-04-08', $created['ucp']['version'], 'UCP バージョンを広告する');

        // ucp エンベロープ: payment_handlers は checkout 応答で必須 (response_checkout_schema)、
        // capabilities はこの操作に関係する root capability (dev.ucp.shopping.checkout) を載せる。
        $this->assertArrayHasKey('payment_handlers', $created['ucp'], 'MUST: ucp.payment_handlers is REQUIRED in checkout responses');
        $this->assertStringContainsString('"payment_handlers":{}', (string) $this->client->getResponse()->getContent(), 'ucp.payment_handlers MUST serialize as {} (object) even when no handler is registered');
        $this->assertArrayHasKey('dev.ucp.shopping.checkout', $created['ucp']['capabilities'] ?? [], 'ucp.capabilities MUST list the root capability relevant to this operation');
        $this->assertSame('2026-04-08', $created['ucp']['capabilities']['dev.ucp.shopping.checkout'][0]['version'] ?? null);
        $this->assertSame('ready_for_complete', $created['status'], '住所と在庫が揃えば ready_for_complete');
        $this->assertNotEmpty($created['id']);
        $this->assertSame('JPY', $created['currency']);

        // totals: subtotal/total が必ず1つずつ存在する (MUST)。
        $types = array_column($created['totals'], 'type');
        $this->assertCount(1, array_keys($types, 'subtotal', true), 'totals は subtotal をちょうど1つ含む');
        $this->assertCount(1, array_keys($types, 'total', true), 'totals は total をちょうど1つ含む');

        // links: privacy_policy / terms_of_service (法令順守のため必須)。
        $linkTypes = array_column($created['links'], 'type');
        $this->assertContains('privacy_policy', $linkTypes);
        $this->assertContains('terms_of_service', $linkTypes);

        $sessionId = $created['id'];

        // GET 取得。
        $this->client->request(Request::METHOD_GET, '/ucp/checkout-sessions/'.$sessionId);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'get は 200');

        // complete。
        $completed = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/complete', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'complete は 200');
        $this->assertSame('completed', $completed['status'], 'complete 後は completed');
        $this->assertArrayHasKey('order', $completed, 'complete 後は order を含む (MUST)');
        $this->assertNotEmpty($completed['order']['id']);
        $this->assertNotEmpty($completed['order']['permalink_url'], 'order.permalink_url は必須');
    }

    /**
     * 各行は税込のため、内税を tax 行に重ねて出さず、内訳の合計を total に一致させる.
     *
     * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/docs/specification/checkout.md#verification
     */
    public function testTotalsBreakdownSumsToTotal(): void
    {
        foreach ($this->entityManager->getRepository(Payment::class)->findAll() as $Payment) {
            $Payment->setCharge('330');
        }
        $this->entityManager->flush();
        $ProductClass = $this->createPurchasableProductClass();

        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $amounts = array_column($created['totals'], 'amount', 'type');
        $this->assertSame(330, $amounts['fee'] ?? null, '決済手数料を含む応答である前提');
        $this->assertArrayNotHasKey('tax', $amounts, '税込の内訳に内税を重ねて出さない');

        $total = $amounts['total'];
        unset($amounts['total']);
        $this->assertSame($total, array_sum($amounts), 'totals の内訳の合計は total と一致する (不一致ならプラットフォームは自動で complete してはならない)');
    }

    /**
     * exchangePaymentToken() が契約に反して例外を投げても HTTP 500 にせずビジネス系エラーへ写像する.
     *
     * 本メソッドは complete の状態機械の**外側** (controller のペイロード解決時) で呼ばれるため、
     * {@link \Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutCompletionService} が
     * authorize/capture に対して持つ例外の砦が効かない。
     */
    public function testPaymentTokenExchangeExceptionIsMappedToBusinessError(): void
    {
        // 決済ハンドラのレジストリを差し替えるため、リクエスト毎の kernel 再起動を止める。
        $this->client->disableReboot();
        self::getContainer()->set(
            AgentCheckoutPaymentHandlerRegistry::class,
            new AgentCheckoutPaymentHandlerRegistry([$this->throwingUcpHandler()]),
        );

        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));

        $completed = $this->postJson('/ucp/checkout-sessions/'.$created['id'].'/complete', [
            'payment' => ['instruments' => [['handler_id' => self::THROWING_HANDLER_ID, 'credential' => ['token' => 'tok_broken']]]],
        ]);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'ハンドラの例外を HTTP 500 にしない');
        $this->assertNotSame('completed', $completed['status'], '支払データを解決できないセッションは確定しない');
        $this->assertNotEmpty($completed['messages'] ?? [], 'ビジネス系エラーとして messages[] を返す');
        $this->assertNotSame('', $completed['messages'][0]['content'] ?? '', 'メッセージ本文が空でない');
        $this->assertSame('error', $completed['messages'][0]['type'] ?? null);
    }

    /**
     * exchangePaymentToken() で例外を投げる UCP 決済ハンドラ (契約違反のシミュレート).
     */
    private function throwingUcpHandler(): UcpPaymentHandlerInterface
    {
        return new class implements UcpPaymentHandlerInterface {
            public function getHandlerId(): string
            {
                return UcpCheckoutControllerTest::THROWING_HANDLER_ID;
            }

            public function exchangePaymentToken(array $credential): array
            {
                throw new \RuntimeException('PSP tokenization endpoint is unreachable.');
            }

            public function authorize(Order $order, array $paymentData, array $paymentReference = []): PaymentOutcome
            {
                return PaymentOutcome::completed('should_not_be_reached');
            }

            public function capture(Order $order, array $paymentData, PaymentOutcome $authorization): PaymentOutcome
            {
                return PaymentOutcome::completed('should_not_be_reached');
            }

            public function supports(Order $order): bool
            {
                return true;
            }
        };
    }

    public function testCreateWithoutAddressIsIncomplete(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');

        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId(), withAddress: false));

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('incomplete', $created['status'], '住所未確定なら incomplete');
        $this->assertNotEmpty($created['messages'], '住所要求のメッセージを含む');
        $this->assertSame('recoverable', $created['messages'][0]['severity'], '住所は update で再入力可能なため recoverable');
        $this->assertSame('missing', $created['messages'][0]['code'] ?? null, 'MUST: error messages carry a code (message_error.json required)');
        $this->assertSame('$.fulfillment', $created['messages'][0]['path'] ?? null, '未入力の項目を path で示す');
    }

    public function testStockWarningCarriesCode(): void
    {
        $ProductClass = $this->createPurchasableProductClass('1');
        $payload = $this->createPayload((int) $ProductClass->getId());
        $payload['line_items'][0]['quantity'] = 999;

        $created = $this->postJson('/ucp/checkout-sessions', $payload);

        $this->assertNotEmpty($created['messages'] ?? [], '在庫超過は messages[] で通知する');
        $this->assertSame('warning', $created['messages'][0]['type']);
        $this->assertSame('quantity_adjusted', $created['messages'][0]['code'] ?? null, 'MUST: warning messages carry a code (message_warning.json required)');
    }

    public function testGetUnknownSessionReturns404(): void
    {
        $this->client->request(Request::METHOD_GET, '/ucp/checkout-sessions/ucp_cs_does_not_exist');
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), '存在しない/他マーチャントのセッションは 404');
    }

    public function testIdempotentCreateReplaysSameSession(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());

        $first = $this->postJson('/ucp/checkout-sessions', $payload, 'POST', ['HTTP_Idempotency-Key' => 'idem-key-1']);
        $second = $this->postJson('/ucp/checkout-sessions', $payload, 'POST', ['HTTP_Idempotency-Key' => 'idem-key-1']);

        $this->assertSame($first['id'], $second['id'], 'MUST NOT re-execute: 同一キーは同じセッションをリプレイする');

        // リプレイ本文は DB の json 列 (assoc decode) から戻るため、空の payment_handlers が [] に退行しやすい。
        $this->assertStringContainsString('"payment_handlers":{}', (string) $this->client->getResponse()->getContent(), 'ucp.payment_handlers MUST serialize as {} (object) on replayed responses too');
    }

    public function testCancel(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];

        $canceled = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/cancel', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('canceled', $canceled['status'], 'cancel 後は canceled');
    }

    public function testCancelCompletedSessionReturns422(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];
        $completed = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/complete', []);
        $this->assertSame('completed', $completed['status'], '前提: complete 済');

        $result = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/cancel', []);
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), '完了済セッションの cancel は 422');
        $this->assertSame('invalid_session_state', $result['code']);
        $this->assertSame(CheckoutSessionStatus::COMPLETED, $this->fetchStatusId($sessionId), '拒否後も DB 上は completed のまま');
    }

    /**
     * 期限切れのセッションは終端のため cancel できず、expired のまま残る (#7229).
     */
    public function testCancelExpiredSessionReturns422AndKeepsStatus(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];
        $this->forceStatus($sessionId, CheckoutSessionStatus::EXPIRED);

        $result = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/cancel', []);
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), '期限切れセッションの cancel は 422');
        $this->assertSame('invalid_session_state', $result['code']);
        $this->assertSame(CheckoutSessionStatus::EXPIRED, $this->fetchStatusId($sessionId), 'expired を canceled に書き換えない');
    }

    /**
     * 取消済のセッションへの再 cancel は 422 で、canceled のまま残る (#7229).
     */
    public function testCancelCanceledSessionReturns422AndKeepsStatus(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];
        $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/cancel', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '1 回目の cancel は 200');

        $result = $this->postJson('/ucp/checkout-sessions/'.$sessionId.'/cancel', []);
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), '取消済セッションの再 cancel は 422');
        $this->assertSame('invalid_session_state', $result['code']);
        $this->assertSame(CheckoutSessionStatus::CANCELED, $this->fetchStatusId($sessionId), '拒否後も DB 上は canceled のまま');
    }

    /**
     * 同じ Idempotency-Key での cancel の再送は初回の 200 をリプレイし、キー無しなら終端として 422 になる (#7229).
     */
    public function testCancelReplayWithSameIdempotencyKeyReturnsOriginal200(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/ucp/checkout-sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];
        $uri = '/ucp/checkout-sessions/'.$sessionId.'/cancel';

        $first = $this->postJson($uri, [], 'POST', ['HTTP_Idempotency-Key' => 'idem-ucp-cancel']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '初回の cancel は 200');
        $this->assertSame('canceled', $first['status']);

        $second = $this->postJson($uri, [], 'POST', ['HTTP_Idempotency-Key' => 'idem-ucp-cancel']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '同じキーの再送は初回の 200 をリプレイする');
        // リプレイのボディは JSON カラムから復元され、MySQL の JSON 型はオブジェクトのキーを並べ替えて保存するため、キー順を揃えて比べる。
        $this->assertSame($this->sortKeysRecursively($first), $this->sortKeysRecursively($second), 'リプレイは初回と同じボディを返す');

        $other = $this->postJson($uri, []);
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), 'キー無しの cancel は終端として 422');
        $this->assertSame('invalid_session_state', $other['code']);
        $this->assertSame(CheckoutSessionStatus::CANCELED, $this->fetchStatusId($sessionId), 'DB 上は canceled のまま');
    }

    /**
     * 回収処理 (#7221) が未実装で expired へ遷移させる経路が無いため、DB 上のステータスを直接書き換える.
     */
    private function forceStatus(string $sessionId, int $statusId): void
    {
        /** @var CheckoutSession $session */
        $session = $this->entityManager->getRepository(CheckoutSession::class)->findOneBy(['session_id' => $sessionId]);
        $session->setStatus($this->entityManager->find(CheckoutSessionStatus::class, $statusId));
        $this->entityManager->flush();
    }

    /**
     * ORM の identity map を経由せず、DB に保存されたステータス id を読む.
     */
    private function fetchStatusId(string $sessionId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT checkout_session_status_id FROM dtb_checkout_session WHERE session_id = ?',
            [$sessionId],
        );
    }

    /**
     * 連想配列のキーを再帰的に昇順へ並べる (リストは要素の順序を保つ).
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function sortKeysRecursively(array $value): array
    {
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = $this->sortKeysRecursively($child);
            }
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    public function testDisabledFlagReturns404(): void
    {
        $baseInfo = self::getContainer()->get(BaseInfoRepository::class)->get();
        $baseInfo->setUcpCheckoutEnabled(false);
        $this->entityManager->flush();

        $this->client->request(Request::METHOD_GET, '/ucp/checkout-sessions/ucp_cs_anything');
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), 'ucp_checkout_enabled=false なら 404');
    }
}
