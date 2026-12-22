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

namespace Eccube\Controller\AgentCommerce;

use Eccube\Controller\AbstractController;
use Eccube\Entity\CheckoutSession;
use Eccube\Entity\Master\AgentProtocol;
use Eccube\Entity\Master\CheckoutSessionStatus;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Repository\CheckoutSessionRepository;
use Eccube\Repository\Master\AgentProtocolRepository;
use Eccube\Repository\Master\CheckoutSessionStatusRepository;
use Eccube\Service\AgentCommerce\Acp\AcpCheckoutSessionMapper;
use Eccube\Service\AgentCommerce\Acp\AcpMessageMapper;
use Eccube\Service\AgentCommerce\AgentCheckoutPurchaseFlowAdapter;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutAddress;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutAddressValidator;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutCompletionService;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutLineItem;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutRequest;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutSessionLocker;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutSessionTerminator;
use Eccube\Service\AgentCommerce\CheckoutSession\CustomerResolverInterface;
use Eccube\Service\AgentCommerce\Exception\AgentCheckoutErrorCode;
use Eccube\Service\AgentCommerce\Exception\AgentCheckoutException;
use Eccube\Service\AgentCommerce\Exception\IdempotencyConflictException;
use Eccube\Service\AgentCommerce\Idempotency\AgentCheckoutIdempotencyStore;
use Eccube\Service\AgentCommerce\JsonObjectFieldNormalizer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * ACP (Agentic Commerce Protocol) checkout の REST エンドポイント.
 *
 * 2026-04-17 の Agentic Checkout を 5 エンドポイントで提供する (正準パスは `/checkout_sessions`):
 * - POST   /acp/checkout_sessions            (create)   -> 201
 * - POST   /acp/checkout_sessions/{id}       (update)   -> 200
 * - GET    /acp/checkout_sessions/{id}       (get)      -> 200
 * - POST   /acp/checkout_sessions/{id}/complete         -> 200 (order)
 * - POST   /acp/checkout_sessions/{id}/cancel           -> 200 (canceled) / 405 (終端)
 *
 * 設計:
 * - セッションレスなエージェント向けに {@link CheckoutSession} で Cart/Order を束ねる。
 * - 見積/確定は通常購入と同一の shopping flow を {@link AgentCheckoutPurchaseFlowAdapter} 経由で再利用。
 * - complete は「中断 → 再開」状態機械 ({@link AgentCheckoutCompletionService})。3DS は
 *   `authentication_required` という正常な中間状態として返る (エラーではない)。
 * - **2 系統エラー**: プロトコル系は HTTP 4xx/5xx + flat Error ({type, code, message, param?})、
 *   ビジネス系は HTTP 200 + messages[]。
 * - インバウンド認証は OAuth2 Bearer (`acp:checkout` scope、{@link AcpAuthenticationSubscriber} が適用)。
 * - **Idempotency-Key は全 POST で必須** (欠落=400 / 異内容=422 / 処理中=409)。
 * - `acp_checkout_enabled` が false のときは NotFoundHttpException (ルートは削除しない既存パターン)。
 *
 * @see https://github.com/EC-CUBE/ec-cube/issues/6776
 * @see https://github.com/agentic-commerce-protocol/agentic-commerce-protocol ACP openapi.agentic_checkout.yaml (2026-04-17)
 */
class AcpCheckoutController extends AbstractController
{
    /**
     * 空でも JSON object ({}) で配信しなければならないフィールド (ドット区切り).
     *
     * @var list<string>
     */
    private const JSON_OBJECT_FIELDS = ['capabilities'];

    public function __construct(
        private readonly BaseInfoRepository $baseInfoRepository,
        private readonly CheckoutSessionRepository $checkoutSessionRepository,
        private readonly AgentProtocolRepository $agentProtocolRepository,
        private readonly CheckoutSessionStatusRepository $statusRepository,
        private readonly AgentCheckoutPurchaseFlowAdapter $purchaseFlowAdapter,
        private readonly AcpCheckoutSessionMapper $mapper,
        private readonly AcpMessageMapper $messageMapper,
        private readonly AgentCheckoutIdempotencyStore $idempotencyStore,
        private readonly CustomerResolverInterface $customerResolver,
        private readonly AgentCheckoutCompletionService $completionService,
        private readonly AgentCheckoutSessionLocker $locker,
        private readonly AgentCheckoutSessionTerminator $terminator,
        private readonly AgentCheckoutAddressValidator $addressValidator,
    ) {
    }

    #[Route(path: '/acp/checkout_sessions', name: 'acp_checkout_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->assertEnabled();

        return $this->withIdempotency($request, function () use ($request): array {
            try {
                $payload = $this->decodeBody($request);
                $checkoutRequest = $this->mapper->toCheckoutRequest($payload, $this->resolveAgentId($request));

                $session = (new CheckoutSession())
                    ->setSessionId($this->generateSessionId())
                    ->setProtocol($this->agentProtocolRepository->find(AgentProtocol::ACP))
                    ->setStatus($this->findStatus(CheckoutSessionStatus::INCOMPLETE))
                    ->setCurrencyCode($checkoutRequest->currencyCode)
                    ->setAgentId($checkoutRequest->agentId)
                    ->setMetadata(['line_items' => $this->lineItemsMetadata($checkoutRequest)]);

                return ['status' => 201, 'body' => $this->buildAndPersist($session, $checkoutRequest)];
            } catch (AgentCheckoutException $e) {
                return $this->protocolError(400, $e->getErrorCode()->value, $e->getMessage());
            }
        });
    }

    #[Route(path: '/acp/checkout_sessions/{sessionId}', name: 'acp_checkout_update', methods: ['POST'])]
    public function update(Request $request, string $sessionId): JsonResponse
    {
        $this->assertEnabled();
        $session = $this->findSession($request, $sessionId);

        return $this->withIdempotency($request, function () use ($request, $session): array {
            try {
                $payload = $this->decodeBody($request);
                $checkoutRequest = $this->mapper->toCheckoutRequest($payload, $this->resolveAgentId($request));

                return $this->locker->transactional($session, function (CheckoutSession $session) use ($checkoutRequest): array {
                    if ($this->terminator->isOverdue($session)) {
                        // 期限切れの回収はコミットさせる (在庫を戻す)。
                        $this->terminator->expire($session);

                        return $this->protocolError(400, 'invalid_session_state', 'The checkout session has expired.');
                    }

                    // 見積を差し替えられるのは確定前の 2 状態だけ。中断中 (在庫引当済み) や終端のセッションで
                    // Order を作り直すと、引き当てた在庫が孤立し、確定済み受注との紐付けも外れる。
                    if (!in_array($session->getStatus()?->getId(), [CheckoutSessionStatus::INCOMPLETE, CheckoutSessionStatus::READY], true)) {
                        return $this->protocolError(400, 'invalid_session_state', 'The checkout session can no longer be updated.');
                    }

                    $session->setMetadata(array_merge($session->getMetadata() ?? [], ['line_items' => $this->lineItemsMetadata($checkoutRequest)]));

                    return ['status' => 200, 'body' => $this->buildAndPersist($session, $checkoutRequest)];
                });
            } catch (AgentCheckoutException $e) {
                return $this->protocolError(400, $e->getErrorCode()->value, $e->getMessage());
            }
        });
    }

    #[Route(path: '/acp/checkout_sessions/{sessionId}', name: 'acp_checkout_get', methods: ['GET'])]
    public function get(Request $request, string $sessionId): JsonResponse
    {
        $this->assertEnabled();
        $session = $this->findSession($request, $sessionId);

        $order = $session->getOrder();
        $body = $order !== null
            ? $this->mapper->buildResponseFromOrder($session, $order, [])
            : $this->mapper->buildProvisionalResponse($session, $this->provisionalRequestFromSession($session), []);

        // object 必須フィールドの {} 保証は HTTP 境界 (create/update/complete/cancel と同じ normalizer) に寄せる。
        return new JsonResponse(JsonObjectFieldNormalizer::normalize($body, self::JSON_OBJECT_FIELDS), Response::HTTP_OK);
    }

    #[Route(path: '/acp/checkout_sessions/{sessionId}/complete', name: 'acp_checkout_complete', methods: ['POST'])]
    public function complete(Request $request, string $sessionId): JsonResponse
    {
        $this->assertEnabled();
        $session = $this->findSession($request, $sessionId);

        return $this->withIdempotency($request, function () use ($request, $session): array {
            $order = $session->getOrder();
            if ($order === null) {
                return $this->protocolError(400, 'invalid_session_state', 'The checkout session is not ready for completion.');
            }

            try {
                // decodeBody は不正 JSON で AgentCheckoutException を投げるため try 内に置き、
                // create/update と同じく 400 プロトコルエラーへ変換する (500 にしない)。
                $payload = $this->decodeBody($request);
                $paymentData = is_array($payload['payment_data'] ?? null) ? $payload['payment_data'] : [];

                // 3DS: authentication_required 状態で authentication_result 無しの再開 complete は 400 requires_3ds。
                if ($this->isAuthenticationPending($session) && !isset($paymentData['authentication_result'])) {
                    return $this->protocolError(400, 'requires_3ds', 'This checkout session requires issuer authentication. The request must include "authentication_result".', '$.authentication_result');
                }

                // エージェントが選んだ決済ハンドラ (payment_data.handler_id)。対応する Payment の割り当ては、
                // 状態機械がセッションのロック後の Order に対して行う (sort_no 非依存。ロック前の Order には割り当てない)。
                $handlerId = is_string($paymentData['handler_id'] ?? null) ? $paymentData['handler_id'] : null;

                // complete は状態機械 (#6777)。3DS/escalation はエラーでなく requires_action 等の中間状態として返る。
                $result = $this->completionService->complete($session, $paymentData, $handlerId);
            } catch (AgentCheckoutException $e) {
                $param = $e->getErrorCode() === AgentCheckoutErrorCode::PAYMENT_HANDLER_NOT_FOUND ? '$.payment_data.handler_id' : null;

                return $this->protocolError(400, $e->getErrorCode()->value, $e->getMessage(), $param);
            }

            $acpMessages = $this->messageMapper->toAcpMessages($result->messages);

            // 応答はロック内で確定した Order から作る (ロック前に読んだ Order は並行する update で古くなり得る)。
            $lockedOrder = $result->order ?? $session->getOrder() ?? $order;

            return ['status' => 200, 'body' => $this->mapper->buildResponseFromOrder($session, $lockedOrder, $acpMessages, $result->actionData)];
        }, reclaimAbandoned: true);
    }

    #[Route(path: '/acp/checkout_sessions/{sessionId}/cancel', name: 'acp_checkout_cancel', methods: ['POST'])]
    public function cancel(Request $request, string $sessionId): JsonResponse
    {
        $this->assertEnabled();
        $session = $this->findSession($request, $sessionId);

        return $this->withIdempotency($request, fn (): array => $this->locker->transactional($session, function (CheckoutSession $session): array {
            if ($this->terminator->isTerminal($session)) {
                // 終端 (完了/取消/期限切れ) のセッションは取消不可 (ACP: 405 Not Allowed)。
                // expired を canceled に書き換えると、期限切れと明示的な取消の区別が失われる。
                return $this->protocolError(405, 'not_allowed', 'A completed, canceled, or expired checkout session cannot be canceled.');
            }

            // 中断中 (在庫引当済み) なら在庫を回収してから canceled にする。
            $this->terminator->cancel($session);

            $order = $session->getOrder();
            $body = $order !== null
                ? $this->mapper->buildResponseFromOrder($session, $order, [])
                : $this->mapper->buildProvisionalResponse($session, $this->provisionalRequestFromSession($session), []);

            return ['status' => 200, 'body' => $body];
        }), reclaimAbandoned: true);
    }

    /**
     * 中立リクエストからセッションを確定 (見積) し、レスポンスボディを返す.
     *
     * 住所未確定なら暫定見積 + not_ready_for_payment、住所ありなら shopping flow で再計算する。
     *
     * @return array<string, mixed>
     */
    private function buildAndPersist(CheckoutSession $session, AgentCheckoutRequest $checkoutRequest): array
    {
        if ($checkoutRequest->buyer === null) {
            // 以前の見積の Order を外す (残すと、GET が更新前の明細・合計を返す)。明細は metadata から暫定表示する。
            $session->setOrder()
                ->setStatus($this->findStatus(CheckoutSessionStatus::INCOMPLETE));
            $this->entityManager->persist($session);
            $this->entityManager->flush();

            $messages = $this->messageMapper->toAcpMessages([
                new AgentCheckoutMessage(
                    AgentCheckoutMessageLevel::ERROR,
                    'Shipping address is required to calculate shipping and complete checkout.',
                    AgentCheckoutMessageCode::ADDRESS_REQUIRED,
                ),
            ]);

            return $this->mapper->buildProvisionalResponse($session, $checkoutRequest, $messages);
        }

        // 住所は店頭のフォームと同じ基準で検証する。都道府県を解決できない住所のまま見積ると送料が
        // 0 円で計算され、ready のまま確定できてしまう。
        $buyer = $this->addressValidator->normalize($checkoutRequest->buyer);
        $addressErrors = $this->addressValidator->validate($buyer);
        if ($addressErrors !== []) {
            // 以前の見積の Order を外す (残すと、GET が更新前の明細・合計を返す)。明細は metadata から暫定表示する。
            $session->setOrder()
                ->setStatus($this->findStatus(CheckoutSessionStatus::INCOMPLETE));
            $this->entityManager->persist($session);
            $this->entityManager->flush();

            return $this->mapper->buildProvisionalResponse($session, $checkoutRequest, $this->messageMapper->toAcpMessages($addressErrors));
        }
        $checkoutRequest = $checkoutRequest->withBuyer($buyer);

        $result = $this->purchaseFlowAdapter->buildOrder($checkoutRequest, $this->customerResolver->resolve($session));
        $order = $result->order;

        $session
            ->setOrder($order)
            ->setBuyerData($this->buyerData($checkoutRequest->buyer))
            ->setStatus($this->findStatus($result->hasError() ? CheckoutSessionStatus::INCOMPLETE : CheckoutSessionStatus::READY));
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        return $this->mapper->buildResponseFromOrder($session, $order, $this->messageMapper->toAcpMessages($result->messages));
    }

    /**
     * Idempotency-Key を考慮してハンドラを実行し JsonResponse を返す.
     *
     * ACP は全 POST で Idempotency-Key が必須 (欠落=400)。同一キーの異内容=422、処理中=409。
     *
     * @param callable(): array{status: int, body: array<string, mixed>} $handler
     * @param bool $reclaimAbandoned 放棄された予約を取り直して再実行するか (complete / cancel のみ。{@link AgentCheckoutIdempotencyStore::execute()} を参照)
     */
    private function withIdempotency(Request $request, callable $handler, bool $reclaimAbandoned = false): JsonResponse
    {
        $key = $request->headers->get('Idempotency-Key');
        if ($key === null || $key === '') {
            return new JsonResponse(
                ['type' => 'invalid_request', 'code' => 'idempotency_key_required', 'message' => 'Idempotency-Key header is required on all POST requests.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        // 認証済みクライアント (AcpAuthenticationSubscriber が設定) を主体として名前空間化し、越境リプレイを防ぐ。
        $subject = $request->attributes->get('acp_client_id');
        $subject = is_string($subject) ? $subject : null;
        $requestHash = $this->idempotencyStore->hashRequest([
            'path' => $request->getPathInfo(),
            'method' => $request->getMethod(),
            'body' => $request->getContent(),
            'agent' => $subject,
        ]);

        try {
            $result = $this->idempotencyStore->execute($key, $requestHash, $handler, $subject, $reclaimAbandoned);
        } catch (IdempotencyConflictException $e) {
            if ($e->isInFlight()) {
                return new JsonResponse(
                    ['type' => 'invalid_request', 'code' => 'idempotency_in_flight', 'message' => 'A request with this Idempotency-Key is currently being processed.'],
                    Response::HTTP_CONFLICT,
                );
            }

            return new JsonResponse(
                ['type' => 'invalid_request', 'code' => 'idempotency_conflict', 'message' => 'Idempotency-Key has already been used with a different request body.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // capabilities は空でも object ({}) 必須 (CheckoutSessionBase.capabilities)。リプレイ本文は DB の
        // json 列 (assoc decode) から戻るため mapper の stdClass が [] に退行する。配信直前に揃える。
        $response = new JsonResponse(JsonObjectFieldNormalizer::normalize($result['body'], self::JSON_OBJECT_FIELDS), $result['status']);
        if ($result['replayed']) {
            // リプレイされたレスポンスである旨を広告する (SHOULD)。
            $response->headers->set('Idempotent-Replayed', 'true');
        }

        return $response;
    }

    /**
     * プロトコル系エラー (flat Error) を組み立てる.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function protocolError(int $status, string $code, string $message, ?string $param = null): array
    {
        $body = ['type' => 'invalid_request', 'code' => $code, 'message' => $message];
        if ($param !== null) {
            $body['param'] = $param;
        }

        return ['status' => $status, 'body' => $body];
    }

    private function assertEnabled(): void
    {
        if (!$this->baseInfoRepository->get()->isAcpCheckoutEnabled()) {
            throw new NotFoundHttpException('ACP checkout is not enabled.');
        }
    }

    private function findSession(Request $request, string $sessionId): CheckoutSession
    {
        $session = $this->checkoutSessionRepository->findOneBySessionId($sessionId);
        if ($session === null
            || $session->getProtocol()?->getId() !== AgentProtocol::ACP
            || $session->getAgentId() !== $this->resolveAgentId($request)
        ) {
            // 他プロトコル/他マーチャント/他エージェントのセッションへの越境アクセスを遮断する
            // (主体不一致は存在を秘匿して 404)。session_id は乱数で列挙不可だが、漏洩時の越境も防ぐ。
            throw new NotFoundHttpException(sprintf('Checkout session "%s" was not found.', $sessionId));
        }

        return $session;
    }

    private function findStatus(int $id): CheckoutSessionStatus
    {
        /** @var CheckoutSessionStatus $status */
        $status = $this->statusRepository->find($id);

        return $status;
    }

    /**
     * セッションが追加認証 (3DS / authentication_required) の再開待ちか.
     *
     * REQUIRES_ACTION かつ metadata の payment_action が 3DS を示す場合に true。
     */
    private function isAuthenticationPending(CheckoutSession $session): bool
    {
        if ($session->getStatus()?->getId() !== CheckoutSessionStatus::REQUIRES_ACTION) {
            return false;
        }

        $action = $session->getMetadata()['payment_action'] ?? [];
        if (!is_array($action)) {
            return false;
        }

        return ($action['intervention'] ?? null) === '3ds'
            || ($action['type'] ?? null) === '3ds'
            || ($action['authentication_required'] ?? false) === true
            || isset($action['authentication_metadata']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(Request $request): array
    {
        $content = $request->getContent();
        if ($content === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AgentCheckoutException(AgentCheckoutErrorCode::EMPTY_LINE_ITEMS, 'Malformed JSON request body.', $e);
        }

        if (!is_array($decoded)) {
            return [];
        }

        $normalized = [];
        foreach ($decoded as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    private function generateSessionId(): string
    {
        return 'acp_cs_'.bin2hex(random_bytes(16));
    }

    private function resolveAgentId(Request $request): ?string
    {
        $clientId = $request->attributes->get('acp_client_id');

        return is_string($clientId) ? $clientId : null;
    }

    /**
     * @return list<array{pc: int, qty: int}>
     */
    private function lineItemsMetadata(AgentCheckoutRequest $checkoutRequest): array
    {
        return array_map(
            static fn (AgentCheckoutLineItem $item): array => ['pc' => $item->productClassId, 'qty' => $item->quantity],
            $checkoutRequest->lineItems
        );
    }

    /**
     * GET/cancel で Order 未生成のセッションを暫定表示するため、metadata から明細を復元する.
     */
    private function provisionalRequestFromSession(CheckoutSession $session): AgentCheckoutRequest
    {
        $lineItems = [];
        $stored = $session->getMetadata()['line_items'] ?? [];
        if (is_array($stored)) {
            foreach ($stored as $entry) {
                if (is_array($entry) && isset($entry['pc'], $entry['qty'])) {
                    $lineItems[] = new AgentCheckoutLineItem((int) $entry['pc'], (int) $entry['qty']);
                }
            }
        }

        return new AgentCheckoutRequest($lineItems, null, $session->getCurrencyCode(), AgentProtocol::ACP);
    }

    /**
     * 中立住所 DTO を buyer_data (echo 用) へ写す.
     *
     * @return array<string, mixed>
     */
    private function buyerData(AgentCheckoutAddress $address): array
    {
        return array_filter([
            'family_name' => $address->name01,
            'given_name' => $address->name02,
            'email' => $address->email,
            'phone' => $address->phoneNumber,
        ], static fn ($value): bool => $value !== null);
    }
}
