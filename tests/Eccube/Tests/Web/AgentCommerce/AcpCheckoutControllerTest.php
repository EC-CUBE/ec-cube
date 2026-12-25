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
use Eccube\Entity\ProductClass;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Tests\EccubeTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Layer 2 (エンドポイント単体) tests for AcpCheckoutController.
 *
 * ACP checkout の 5 エンドポイントを HTTP レベルで検証する。create→get→complete のハッピーパス、
 * 住所未確定、他セッション遮断 (404)、Idempotency (必須/リプレイ/異内容 422)、cancel、
 * OAuth2 認証 (欠落 401 / scope 不足 403)、フラグ無効 404 を確認する。
 *
 * @see https://github.com/EC-CUBE/ec-cube/issues/6776
 * @see https://github.com/agentic-commerce-protocol/agentic-commerce-protocol ACP openapi.agentic_checkout.yaml (2026-04-17)
 */
final class AcpCheckoutControllerTest extends EccubeTestCase
{
    private const TOKEN = 'acp-checkout-token';

    protected function setUp(): void
    {
        parent::setUp();

        $baseInfo = self::getContainer()->get(BaseInfoRepository::class)->get();
        $baseInfo->setAcpCheckoutEnabled(true);
        $this->entityManager->flush();
    }

    private function createPurchasableProductClass(string $stock = '100'): ProductClass
    {
        $Product = $this->createProduct('ACP チェックアウトテスト商品', 1);
        /** @var ProductClass $ProductClass */
        $ProductClass = $Product->getProductClasses()[0];
        $ProductClass->setStock($stock);
        $ProductClass->setStockUnlimited(false);
        $ProductClass->getProductStock()->setStock($stock);
        $this->entityManager->flush();

        return $ProductClass;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $server 追加サーバパラメータ (Idempotency-Key 等)
     *
     * @return array<string, mixed>
     */
    private function postJson(string $uri, array $body, array $server = [], bool $auth = true): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($auth) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.self::TOKEN;
        }
        $server['HTTP_Idempotency-Key'] ??= 'idem-'.bin2hex(random_bytes(8));

        $this->client->request(Request::METHOD_POST, $uri, [], [], array_merge($headers, $server), (string) json_encode($body));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $uri, bool $auth = true): array
    {
        $server = $auth ? ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN] : [];
        $this->client->request(Request::METHOD_GET, $uri, [], [], $server);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function createPayload(int $productClassId, bool $withAddress = true): array
    {
        $payload = [
            'currency' => 'jpy',
            'line_items' => [['id' => (string) $productClassId, 'quantity' => 1]],
            'buyer' => ['first_name' => '太郎', 'last_name' => '山田', 'email' => 'acp-agent@example.com', 'phone_number' => '0612345678'],
        ];

        if ($withAddress) {
            $payload['fulfillment_details'] = [
                'name' => '山田 太郎',
                'phone_number' => '0612345678',
                'email' => 'acp-agent@example.com',
                'address' => [
                    'name' => '山田 太郎',
                    'line_one' => '梅田1-1-1',
                    'line_two' => '',
                    'city' => '大阪市北区',
                    'state' => '大阪府',
                    'country' => 'JP',
                    'postal_code' => '5300001',
                ],
            ];
        }

        return $payload;
    }

    public function testCreateGetCompleteHappyPath(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');

        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('2026-04-17', $created['protocol']['version'], 'ACP バージョンを広告する');
        $this->assertSame('ready_for_payment', $created['status'], '住所と在庫が揃えば ready_for_payment');
        $this->assertSame('jpy', $created['currency'], 'currency は小文字 ISO 4217');
        $this->assertNotEmpty($created['id']);

        // totals: subtotal/total が必ず存在し display_text を持つ (ACP MUST)。
        $types = array_column($created['totals'], 'type');
        $this->assertContains('subtotal', $types);
        $this->assertContains('total', $types);
        $this->assertArrayHasKey('display_text', $created['totals'][0], 'Total は display_text 必須');

        $sessionId = $created['id'];

        $got = $this->getJson('/acp/checkout_sessions/'.$sessionId);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'get は 200');
        $this->assertSame($sessionId, $got['id']);
        $this->assertStringContainsString('"capabilities":{}', (string) $this->client->getResponse()->getContent(), 'capabilities MUST serialize as {} (object) on GET too');

        $completed = $this->postJson('/acp/checkout_sessions/'.$sessionId.'/complete', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('completed', $completed['status'], 'complete 後は completed');
        $this->assertArrayHasKey('order', $completed, 'complete 後は order を含む');
        $this->assertNotEmpty($completed['order']['id']);
        $this->assertSame($sessionId, $completed['order']['checkout_session_id']);

        // 受注確定後の GET (Order から組み立てる分岐) も同じ正規化を通る。
        $this->getJson('/acp/checkout_sessions/'.$sessionId);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('"capabilities":{}', (string) $this->client->getResponse()->getContent(), 'capabilities MUST serialize as {} (object) on GET of a completed session too');
    }

    public function testCreateWithoutAddressIsNotReadyForPayment(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');

        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId(), withAddress: false));

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('not_ready_for_payment', $created['status'], '住所未確定 (ブロッキングエラー) は not_ready_for_payment');
        $this->assertNotEmpty($created['messages'], '住所要求のメッセージを含む');
    }

    /**
     * 都道府県名として解決できない state では送料を計算できないため、ready_for_payment にせず確定もさせない.
     */
    public function testUnresolvableStateIsNotReadyAndCannotBeCompleted(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());
        $payload['fulfillment_details']['address']['state'] = 'JP-27';

        $created = $this->postJson('/acp/checkout_sessions', $payload);
        $this->assertSame('not_ready_for_payment', $created['status'], '都道府県を解決できない住所は not_ready_for_payment');

        $this->postJson('/acp/checkout_sessions/'.$created['id'].'/complete', []);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), '未確定のセッションは確定できない');
    }

    public function testUnsupportedCurrencyIsRejected(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());
        $payload['currency'] = 'usd';

        $error = $this->postJson('/acp/checkout_sessions', $payload);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), '店舗の通貨以外は受け付けない');
        $this->assertSame('unsupported_currency', $error['code']);
    }

    /**
     * 確定済みのセッションは update で見積を作り直せない (確定済み受注との紐付けが外れるため).
     */
    public function testCompletedSessionCannotBeUpdated(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());
        $created = $this->postJson('/acp/checkout_sessions', $payload);
        $completed = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/complete', []);
        $this->assertSame('completed', $completed['status']);

        $error = $this->postJson('/acp/checkout_sessions/'.$created['id'], $payload);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('invalid_session_state', $error['code']);

        $after = $this->getJson('/acp/checkout_sessions/'.$created['id']);
        $this->assertSame('completed', $after['status'], 'completed のまま');
    }

    public function testGetUnknownSessionReturns404(): void
    {
        $this->getJson('/acp/checkout_sessions/acp_cs_does_not_exist');
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), '存在しない/他マーチャントのセッションは 404');
    }

    public function testOtherAgentSessionIsNotAccessible(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $sessionId = $created['id'];

        // 別クライアント (acp-checkout-token-2) で他エージェントのセッションを GET → 存在を秘匿して 404。
        $server = ['HTTP_AUTHORIZATION' => 'Bearer acp-checkout-token-2'];
        $this->client->request(Request::METHOD_GET, '/acp/checkout_sessions/'.$sessionId, [], [], $server);

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), '他エージェントのセッションは越境アクセス不可 (404)');
    }

    public function testNegativeQuantityReturns400(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());
        // quantity は正の整数のみ許可。負数はプロトコルエラー (400) に寄せる。
        $payload['line_items'][0]['quantity'] = -1;

        $error = $this->postJson('/acp/checkout_sessions', $payload);
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), '不正な line_item は 400');
        $this->assertSame('empty_line_items', $error['code']);
    }

    public function testMalformedJsonOnCompleteReturns400(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));

        // complete に壊れた JSON を送る → 500 ではなく 400 プロトコルエラー (create/update と一貫)。
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
            'HTTP_Idempotency-Key' => 'idem-'.bin2hex(random_bytes(8)),
        ];
        $this->client->request(Request::METHOD_POST, '/acp/checkout_sessions/'.$created['id'].'/complete', [], [], $headers, '{not-json');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), '不正 JSON の complete は 400 (500 にしない)');
    }

    public function testMissingIdempotencyKeyReturns400(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN];
        $this->client->request(Request::METHOD_POST, '/acp/checkout_sessions', [], [], $headers, (string) json_encode($this->createPayload((int) $ProductClass->getId())));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), 'Idempotency-Key 欠落 POST は 400 (MUST)');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('idempotency_key_required', $body['code']);
    }

    public function testIdempotentCreateReplaysSameSession(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $payload = $this->createPayload((int) $ProductClass->getId());

        $first = $this->postJson('/acp/checkout_sessions', $payload, ['HTTP_Idempotency-Key' => 'idem-acp-1']);
        $second = $this->postJson('/acp/checkout_sessions', $payload, ['HTTP_Idempotency-Key' => 'idem-acp-1']);

        $this->assertSame($first['id'], $second['id'], 'MUST NOT re-execute: 同一キー+同一内容は同じセッションをリプレイ');
        $this->assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'), 'リプレイは Idempotent-Replayed: true を付す (SHOULD)');

        // リプレイ本文は DB の json 列 (assoc decode) から戻るため、空の capabilities が [] に退行しやすい。
        // CheckoutSessionBase.capabilities は object 必須なので、生 JSON で {} を保証する。
        $this->assertStringContainsString('"capabilities":{}', (string) $this->client->getResponse()->getContent(), 'capabilities MUST serialize as {} (object) on replayed responses too');
    }

    public function testIdempotencyConflictReturns422(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');

        $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()), ['HTTP_Idempotency-Key' => 'idem-acp-2']);
        // 同一キーで異なる内容 (数量変更) → 422 idempotency_conflict (MUST)。
        $payload2 = $this->createPayload((int) $ProductClass->getId());
        $payload2['line_items'][0]['quantity'] = 2;
        $conflict = $this->postJson('/acp/checkout_sessions', $payload2, ['HTTP_Idempotency-Key' => 'idem-acp-2']);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), '同一キー+異内容は 422');
        $this->assertSame('idempotency_conflict', $conflict['code']);
    }

    public function testCancel(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));

        $canceled = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/cancel', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('canceled', $canceled['status'], 'cancel 後は canceled');
    }

    public function testCancelCompletedSessionReturns405(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->postJson('/acp/checkout_sessions/'.$created['id'].'/complete', []);

        $result = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/cancel', []);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), '完了済セッションの cancel は 405');
        $this->assertSame('not_allowed', $result['code']);
        $this->assertSame(CheckoutSessionStatus::COMPLETED, $this->fetchStatusId($created['id']), '拒否後も DB 上は completed のまま');
    }

    /**
     * 期限切れのセッションは終端のため cancel できず、expired のまま残る (#7229).
     */
    public function testCancelExpiredSessionReturns405AndKeepsStatus(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->forceStatus($created['id'], CheckoutSessionStatus::EXPIRED);

        $result = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/cancel', []);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), '期限切れセッションの cancel は 405');
        $this->assertSame('not_allowed', $result['code']);
        $this->assertSame(CheckoutSessionStatus::EXPIRED, $this->fetchStatusId($created['id']), 'expired を canceled に書き換えない');
    }

    /**
     * 取消済のセッションへの再 cancel は 405 で、canceled のまま残る (#7229).
     */
    public function testCancelCanceledSessionReturns405AndKeepsStatus(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->postJson('/acp/checkout_sessions/'.$created['id'].'/cancel', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '1 回目の cancel は 200');

        $result = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/cancel', []);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), '取消済セッションの再 cancel は 405');
        $this->assertSame('not_allowed', $result['code']);
        $this->assertSame(CheckoutSessionStatus::CANCELED, $this->fetchStatusId($created['id']), '拒否後も DB 上は canceled のまま');
    }

    /**
     * 同じ Idempotency-Key での cancel の再送は初回の 200 をリプレイし、別キーなら終端として 405 になる (#7229).
     */
    public function testCancelReplayWithSameIdempotencyKeyReturnsOriginal200(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $uri = '/acp/checkout_sessions/'.$created['id'].'/cancel';

        $first = $this->postJson($uri, [], ['HTTP_Idempotency-Key' => 'idem-acp-cancel']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '初回の cancel は 200');
        $this->assertSame('canceled', $first['status']);

        $second = $this->postJson($uri, [], ['HTTP_Idempotency-Key' => 'idem-acp-cancel']);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), '同じキーの再送は初回の 200 をリプレイする');
        $this->assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replayed'), 'リプレイは Idempotent-Replayed: true を付す');
        // リプレイのボディは JSON カラムから復元され、MySQL の JSON 型はオブジェクトのキーを並べ替えて保存するため、キー順を揃えて比べる。
        // 連想配列で比べるため、空オブジェクト {} と空配列 [] の違いは検出しない。
        $this->assertSame($this->sortKeysRecursively($first), $this->sortKeysRecursively($second), 'リプレイは初回と同じ内容のボディを返す');

        $other = $this->postJson($uri, []);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), '別キーの cancel は終端として 405');
        $this->assertSame('not_allowed', $other['code']);
        $this->assertSame(CheckoutSessionStatus::CANCELED, $this->fetchStatusId($created['id']), '拒否後も DB 上は canceled のまま');
    }

    /**
     * 回収処理を経ずに終端へ遷移させるため、DB 上のステータスを直接書き換える.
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

    /**
     * ready の後に販売価格が変わったら、complete は確定せず警告と再計算した金額を返す (#7219).
     */
    public function testPriceChangeBeforeCompleteReturnsWarningWithoutCompleting(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $created = $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()));
        $this->assertSame('ready_for_payment', $created['status']);
        $totalBefore = $this->totalOf($created);

        $ProductClass->setPrice02((string) ((int) $ProductClass->getPrice02() * 2));
        $this->entityManager->flush();

        $result = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/complete', []);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->assertSame('ready_for_payment', $result['status'], '確定せず ready_for_payment のまま');
        $this->assertArrayNotHasKey('order', $result, '受注を確定しない');
        $this->assertContains('warning', array_column($result['messages'] ?? [], 'type'), '価格変更を警告で返す');
        $this->assertGreaterThan($totalBefore, $this->totalOf($result), '再計算した金額を返す');

        $completed = $this->postJson('/acp/checkout_sessions/'.$created['id'].'/complete', []);
        $this->assertSame('completed', $completed['status'], '新しい金額の提示後の complete は確定する');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function totalOf(array $body): int
    {
        foreach ($body['totals'] ?? [] as $total) {
            if (($total['type'] ?? null) === 'total') {
                return (int) $total['amount'];
            }
        }
        $this->fail('totals に total が無い');
    }

    public function testMissingBearerReturns401(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()), [], auth: false);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode(), 'Bearer トークン欠落は 401');
    }

    public function testInsufficientScopeReturns403(): void
    {
        $ProductClass = $this->createPurchasableProductClass('100');
        // ucp:checkout のみのトークンで acp:checkout を要求 → protocol 越境で 403。
        $this->postJson('/acp/checkout_sessions', $this->createPayload((int) $ProductClass->getId()), ['HTTP_AUTHORIZATION' => 'Bearer ucp-checkout-token'], auth: false);

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'scope 不足・protocol 越境は 403');
    }

    public function testDisabledFlagReturns404(): void
    {
        $baseInfo = self::getContainer()->get(BaseInfoRepository::class)->get();
        $baseInfo->setAcpCheckoutEnabled(false);
        $this->entityManager->flush();

        $this->getJson('/acp/checkout_sessions/acp_cs_anything');
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), 'acp_checkout_enabled=false なら 404');
    }
}
