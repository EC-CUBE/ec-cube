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

namespace Eccube\Service\AgentCommerce;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Cart;
use Eccube\Entity\CartItem;
use Eccube\Entity\Customer;
use Eccube\Entity\Order;
use Eccube\Entity\Shipping;
use Eccube\Repository\Master\AgentProtocolRepository;
use Eccube\Repository\Master\PrefRepository;
use Eccube\Repository\ProductClassRepository;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutAddress;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessage;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageCode;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutMessageLevel;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutRequest;
use Eccube\Service\AgentCommerce\CheckoutSession\AgentCheckoutResult;
use Eccube\Service\AgentCommerce\Exception\AgentCheckoutErrorCode;
use Eccube\Service\AgentCommerce\Exception\AgentCheckoutException;
use Eccube\Service\AgentCommerce\Payment\AgentPaymentMethodResolverInterface;
use Eccube\Service\OrderHelper;
use Eccube\Service\PurchaseFlow\Processor\DeliveryFeeChangeValidator;
use Eccube\Service\PurchaseFlow\Processor\PaymentChargeChangeValidator;
use Eccube\Service\PurchaseFlow\Processor\PriceChangeValidator;
use Eccube\Service\PurchaseFlow\Processor\TaxRateChangeValidator;
use Eccube\Service\PurchaseFlow\ProcessResult;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Eccube\Service\PurchaseFlow\PurchaseFlowResult;

/**
 * エージェントチェックアウトの中立 DTO を、EC-CUBE の `Cart` → `Order` へ変換し、
 * 既存の shopping flow (`eccube.purchase.flow.shopping`) で税・送料・在庫を再計算するアダプタ.
 *
 * 設計方針 (#6777):
 * - **新規の購入フローは定義せず、通常購入と同一の shopping flow を再利用**する。
 *   これにより税計算・送料・代引手数料・ポイント・在庫引当・受注番号採番のロジックを完全共有する。
 * - 明細は `Cart`/`CartItem` を再利用 (エージェントはセッションを持たないため `CheckoutSession` が束ねる)。
 * - 会員はゲスト購入を基準線とする ({@link \Eccube\Service\AgentCommerce\CheckoutSession\CustomerResolverInterface})。
 *   会員が解決された場合は `Order` に紐づけ、ゲストは住所 DTO から transient な `Customer` を構築する。
 *
 * ビジネス系の結果 (在庫不足・販売停止・配送制限等) は shopping flow の warning/error を
 * {@link AgentCheckoutMessage} へ写し取り、HTTP 200 + messages[] として返せる形にする。
 */
class AgentCheckoutPurchaseFlowAdapter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderHelper $orderHelper,
        private readonly ProductClassRepository $productClassRepository,
        private readonly PrefRepository $prefRepository,
        private readonly AgentProtocolRepository $agentProtocolRepository,
        private readonly PurchaseFlow $shoppingPurchaseFlow,
        private readonly AgentPaymentMethodResolverInterface $paymentMethodResolver,
    ) {
    }

    /**
     * 中立 DTO から `Cart`/`Order` を構築し、shopping flow で見積を計算する.
     *
     * 在庫不足等のビジネス系エラーは例外でなく {@link AgentCheckoutResult::$messages} に反映する。
     * 不正な商品参照・空明細等のプロトコル系エラーは {@link AgentCheckoutException} を投げる。
     */
    public function buildOrder(AgentCheckoutRequest $request, ?Customer $member = null): AgentCheckoutResult
    {
        if ($request->lineItems === []) {
            throw new AgentCheckoutException(AgentCheckoutErrorCode::EMPTY_LINE_ITEMS, 'line items must not be empty');
        }

        $Customer = $member ?? $this->buildGuestCustomer($request->buyer);

        $Cart = $this->buildCart($request);

        $Order = $this->orderHelper->createPurchaseProcessingOrder($Cart, $Customer);
        $Cart->setPreOrderId($Order->getPreOrderId());

        if ($request->protocolId !== null) {
            $Order->setAgentProtocol($this->agentProtocolRepository->find($request->protocolId));
        }
        if ($request->agentId !== null) {
            $Order->setAgentId($request->agentId);
        }

        // 見積算出のため、エージェント決済可能な支払方法を best-effort で割り当てる
        // (sort_no 先頭の自動割当に依存しない)。該当が無ければ既定のまま据え置き、
        // 確定時 (complete) に handler_id 駆動で再解決・厳格判定する。
        $this->paymentMethodResolver->resolve($Order);

        $this->entityManager->flush();

        $messages = $this->runFlow(fn (PurchaseContext $context) => $this->shoppingPurchaseFlow->validate($Order, $context), $Order, $member);
        $this->entityManager->flush();

        return new AgentCheckoutResult($Order, $messages, $Cart);
    }

    /**
     * 在庫・ポイントを引き当て、受注番号を採番する (PurchaseFlow::prepare).
     *
     * EC-CUBE 通常購入の `PaymentMethod::apply()` 相当で、**決済オーソリの「前」**に実行する。
     * ビジネス系エラー (在庫不足・販売制限等) は例外でなく messages[] に反映し、その場合は
     * prepare を行わない。プロトコル系エラー (不正な商品参照等) は呼び出し前段で弾く。
     *
     * 警告 (見積後の価格変更、在庫・販売制限による数量の切り詰め等) が出た場合も prepare を行わない。
     * validate は受注を新しい価格・数量へ書き換えるため、そのまま確定すると購入者が見ていない金額・数量で
     * 受注が成立する。店頭の購入フローが警告で注文手続き画面へ戻すのと同じ扱い
     * ({@link \Eccube\Controller\AbstractShoppingController::executePurchaseFlow()})。
     *
     * 注意: PurchaseFlow の StockReduceProcessor が EntityManager::lock() (悲観ロック) を使うため、
     * **トランザクションがアクティブな状態で呼ぶこと**。トランザクション境界の管理 (および
     * EMV-3DS 等の外部サイト遷移時の中断) は決済オーケストレーション層 (PaymentMethod 相当の
     * 決済ハンドラ / controller) の責務とし、本アダプタ自身はトランザクションを開始しない
     * (決済処理全体を 1 トランザクションで囲うと外部遷移型決済で破綻するため)。
     */
    public function prepare(Order $Order, ?Customer $member = null): AgentCheckoutResult
    {
        $this->forgetStockLocks($Order);

        $messages = $this->runFlow(function (PurchaseContext $context) use ($Order): PurchaseFlowResult {
            $result = $this->shoppingPurchaseFlow->validate($Order, $context);
            if (!$result->hasError() && !$result->hasWarning()) {
                $this->shoppingPurchaseFlow->prepare($Order, $context);
            }

            return $result;
        }, $Order, $member);

        $this->entityManager->flush();

        return new AgentCheckoutResult($Order, $messages);
    }

    /**
     * 注文を確定する (PurchaseFlow::commit). 決済オーソリ/売上の「成功後」に呼ぶ.
     *
     * EC-CUBE 通常購入の `PaymentMethod::checkout()` 成功時相当。{@link prepare()} 済みであること、
     * トランザクションがアクティブであることが前提。
     */
    public function commit(Order $Order, ?Customer $member = null): void
    {
        $context = new PurchaseContext(clone $Order, $member);
        $this->shoppingPurchaseFlow->commit($Order, $context);
        $this->entityManager->flush();
    }

    /**
     * {@link prepare()} で引き当てた在庫・ポイントを戻す (PurchaseFlow::rollback).
     *
     * 決済オーソリ失敗・キャンセル時に呼ぶ (EC-CUBE 通常購入の `PaymentMethod::checkout()` 失敗時相当)。
     */
    public function rollback(Order $Order, ?Customer $member = null): void
    {
        $this->forgetStockLocks($Order);

        $context = new PurchaseContext(clone $Order, $member);
        $this->shoppingPurchaseFlow->rollback($Order, $context);
        $this->entityManager->flush();
    }

    /**
     * 受注の商品在庫について「このリクエストでロック済み」の印を外す.
     *
     * StockReduceProcessor は在庫行をロックしたら ProductStock の非永続フィールド (productClassId) に印を残し、
     * 印があればロックと再読込を省く。店頭の購入は 1 リクエストで 1 回しか在庫を触らないため問題にならないが、
     * エージェントチェックアウトは 1 つの EntityManager でトランザクションを繰り返す (期限切れの一括回収等)。
     * 印が残ったままだと、2 回目以降のトランザクションでロックせず古い在庫値を書き戻し、間に入った
     * 別の購入の在庫の増減を上書きする。在庫を増減する前に印を外し、必ずロックと最新値の再読込をさせる。
     */
    private function forgetStockLocks(Order $Order): void
    {
        foreach ($Order->getProductOrderItems() as $item) {
            $item->getProductClass()?->getProductStock()?->setProductClassId(null);
        }
    }

    /**
     * PurchaseFlow を実行し、warning/error を中立メッセージへ写し取る.
     *
     * @param callable(PurchaseContext): PurchaseFlowResult $flow
     *
     * @return array<int, AgentCheckoutMessage>
     */
    private function runFlow(callable $flow, Order $Order, ?Customer $member): array
    {
        $context = new PurchaseContext(clone $Order, $member);
        $result = $flow($context);

        // PurchaseFlow の結果は自由文のため理由を細分化できない。ItemHolder 由来のエラーは検証失敗の
        // 総称 INVALID を付す。警告は返した Validator で金額の変更と数量調整等を分ける。
        $messages = [];
        foreach ($result->getErrors() as $error) {
            $messages[] = new AgentCheckoutMessage(AgentCheckoutMessageLevel::ERROR, (string) $error->getMessage(), AgentCheckoutMessageCode::INVALID);
        }
        foreach ($result->getWarning() as $warning) {
            $messages[] = new AgentCheckoutMessage(AgentCheckoutMessageLevel::WARNING, (string) $warning->getMessage(), $this->warningCodeFor($warning));
        }

        return $messages;
    }

    /**
     * 警告を返した Validator から理由コードを決める.
     *
     * 金額の変更以外 (在庫・販売制限・販売終了等) は、数量を減らす・0 にする調整のため LIMITED_AVAILABILITY とする。
     */
    private function warningCodeFor(ProcessResult $warning): AgentCheckoutMessageCode
    {
        return match ($warning->getClass()) {
            PriceChangeValidator::class,
            DeliveryFeeChangeValidator::class,
            PaymentChargeChangeValidator::class,
            TaxRateChangeValidator::class => AgentCheckoutMessageCode::PRICE_CHANGED,
            default => AgentCheckoutMessageCode::LIMITED_AVAILABILITY,
        };
    }

    /**
     * 中立明細から永続化された `Cart` を構築する.
     */
    private function buildCart(AgentCheckoutRequest $request): Cart
    {
        $Cart = new Cart();
        // 合計は Order 側の shopping flow で再計算されるため、ここでは NOT NULL 制約を満たす初期値のみ設定する。
        $Cart->setTotalPrice('0');
        $Cart->setDeliveryFeeTotal('0');
        // エージェント所有カートは Web ストアフロント (CartService) の解決対象から除外する。
        // 会員帰属は Order 側 (OrderHelper) に持たせ、Cart の customer_id は常に NULL に保つ
        // ことで、ログイン会員の Web カートに混入・操作されないようにする。
        $Cart->setAgentOwned(true);

        foreach ($request->lineItems as $lineItem) {
            if ($lineItem->quantity < 1) {
                throw new AgentCheckoutException(AgentCheckoutErrorCode::INVALID_QUANTITY, 'quantity must be positive');
            }

            $ProductClass = $this->productClassRepository->find($lineItem->productClassId);
            if ($ProductClass === null) {
                throw new AgentCheckoutException(AgentCheckoutErrorCode::PRODUCT_NOT_FOUND, sprintf('ProductClass #%d not found', $lineItem->productClassId));
            }

            $CartItem = new CartItem();
            $CartItem
                ->setQuantity((string) $lineItem->quantity)
                ->setPrice((string) $ProductClass->getPrice02IncTax())
                ->setProductClass($ProductClass);
            $Cart->addCartItem($CartItem);
            $CartItem->setCart($Cart);
        }

        $this->entityManager->persist($Cart);

        return $Cart;
    }

    /**
     * 住所 DTO から transient (非永続) な会員オブジェクトを構築する (ゲスト購入用).
     *
     * `OrderHelper::createPurchaseProcessingOrder()` は `Customer` のプロパティを `Order`/`Shipping`
     * へコピーするため、id を持たない transient な `Customer` を渡すことでゲストの住所を反映できる。
     */
    private function buildGuestCustomer(?AgentCheckoutAddress $address): Customer
    {
        if ($address === null) {
            throw new AgentCheckoutException(AgentCheckoutErrorCode::MISSING_ADDRESS, 'buyer address is required for guest checkout');
        }

        $this->assertAddressFitsColumns($address);

        $Customer = new Customer();
        $Customer
            ->setName01((string) $address->name01)
            ->setName02((string) $address->name02)
            ->setKana01($address->kana01)
            ->setKana02($address->kana02)
            ->setCompanyName($address->companyName)
            ->setEmail($address->email)
            ->setPhonenumber($address->phoneNumber)
            ->setPostalcode($address->postalCode)
            ->setAddr01($address->addr01)
            ->setAddr02($address->addr02);

        if ($address->prefId !== null) {
            $Pref = $this->prefRepository->find($address->prefId);
            if ($Pref === null) {
                throw new AgentCheckoutException(AgentCheckoutErrorCode::INVALID_PREF, sprintf('Pref #%d not found', $address->prefId));
            }
            $Customer->setPref($Pref);
        }

        return $Customer;
    }

    /**
     * 住所の各項目が、コピー先 (会員・受注・出荷) のカラム長に収まることを確かめる.
     *
     * 収まらない値は flush 時に DB のエラーとなり EntityManager が閉じるため、永続化の前に弾く.
     */
    private function assertAddressFitsColumns(AgentCheckoutAddress $address): void
    {
        $fields = [
            'name01' => $address->name01,
            'name02' => $address->name02,
            'kana01' => $address->kana01,
            'kana02' => $address->kana02,
            'company_name' => $address->companyName,
            'postal_code' => $address->postalCode,
            'addr01' => $address->addr01,
            'addr02' => $address->addr02,
            'email' => $address->email,
            'phone_number' => $address->phoneNumber,
        ];

        foreach ($fields as $field => $value) {
            if ($value === null) {
                continue;
            }
            foreach ([Customer::class, Order::class, Shipping::class] as $class) {
                $metadata = $this->entityManager->getClassMetadata($class);
                if (!$metadata->hasField($field)) {
                    continue;
                }
                $length = $metadata->getFieldMapping($field)->length ?? null;
                if ($length !== null && mb_strlen($value) > $length) {
                    throw new AgentCheckoutException(AgentCheckoutErrorCode::INVALID_ADDRESS, sprintf('"%s" must be at most %d characters', $field, $length));
                }
            }
        }
    }
}
