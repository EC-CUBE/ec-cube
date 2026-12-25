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

namespace Eccube\Service\PurchaseFlow\Processor;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\ItemHolderInterface;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Order;
use Eccube\Service\PointHelper;
use Eccube\Service\PurchaseFlow\ItemHolderValidator;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseProcessor;

/**
 * 受注編集におけるポイント処理.
 */
class PointDiffProcessor extends ItemHolderValidator implements PurchaseProcessor
{
    /**
     * PointDiffProcessor constructor.
     */
    public function __construct(protected EntityManagerInterface $entityManager, protected PointHelper $pointHelper)
    {
    }

    /*
     * ItemHolderValidator
     */
    /**
     * {@inheritdoc}
     */
    #[\Override]
    protected function validate(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        if (!$this->supports($itemHolder, $context)) {
            return;
        }

        $diffUsePoint = $this->getDiffOfUsePoint($itemHolder, $context);

        // 取消し・返品から戻すときに減算されるのは, 編集前との差ではなく編集後の全額
        $newUsePoint = $this->isReactivated($itemHolder, $context) ? $itemHolder->getUsePoint() : $diffUsePoint;

        // 所有ポイント < 新規利用ポイント
        $Customer = $itemHolder->getCustomer();
        if ($diffUsePoint > 0 && $Customer->getPoint() < $newUsePoint) {
            $this->throwInvalidItemException('purchase_flow.over_customer_point');
        }
    }

    /*
     * PurchaseProcessor
     */
    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function prepare(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        if (!$this->supports($itemHolder, $context) || $this->isReactivated($itemHolder, $context)) {
            return;
        }

        $diffUsePoint = $this->getDiffOfUsePoint($itemHolder, $context);

        // ユーザの保有ポイントを減算
        $this->pointHelper->prepare($itemHolder, $diffUsePoint);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function commit(ItemHolderInterface $target, PurchaseContext $context): void
    {
        // 何もしない
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function rollback(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        if (!$this->supports($itemHolder, $context) || $this->isReactivated($itemHolder, $context)) {
            return;
        }

        $diffUsePoint = $this->getDiffOfUsePoint($itemHolder, $context);

        $this->pointHelper->rollback($itemHolder, $diffUsePoint);
    }

    /*
     * Helper methods
     */
    /**
     * Processorが実行出来るかどうかを返す.
     *
     * 以下を満たす場合に実行できる.
     *
     * - ポイント設定が有効であること.
     * - $itemHolderがOrderエンティティであること.
     * - 編集前後いずれかのOrderStatusが新規受付、入金済み、対応中、発送済みのどれかであること
     * - 会員のOrderであること.
     * - PurchaseContextでOriginHolderが渡ってきている
     */
    private function supports(ItemHolderInterface $itemHolder, PurchaseContext $context): bool
    {
        if (!$this->pointHelper->isPointEnabled()) {
            return false;
        }

        if (!$itemHolder instanceof Order) {
            return false;
        }

        if (!$itemHolder->getOrderStatus()) {
            return false;
        }

        if (!$itemHolder->getCustomer()) {
            return false;
        }

        $OriginHolder = $context->getOriginHolder();
        if (is_null($OriginHolder)) {
            return false;
        }

        if ($this->isPointUsed($itemHolder->getOrderStatus())) {
            return true;
        }

        // 注文取消し・返品への変更時は, 編集後の利用ポイントの全額が OrderStateMachine で会員に返還される.
        // 編集前に減算済みのポイントとの差をここで反映しておかないと, 返還額が減算額と食い違う.
        return $OriginHolder instanceof Order
            && $OriginHolder->getOrderStatus()
            && $this->isPointUsed($OriginHolder->getOrderStatus());
    }

    /**
     * 注文取消し・返品から, 利用ポイントを減算する受注ステータスへ戻す編集かどうかを返す.
     *
     * このとき編集前の利用ポイントは返還済みで, 編集後の全額が OrderStateMachine で減算される.
     * ここで編集前との差を減算すると, 二重に減算される.
     */
    private function isReactivated(ItemHolderInterface $itemHolder, PurchaseContext $context): bool
    {
        $OriginHolder = $context->getOriginHolder();

        return $itemHolder instanceof Order
            && $this->isPointUsed($itemHolder->getOrderStatus())
            && $OriginHolder instanceof Order
            && $OriginHolder->getOrderStatus()
            && in_array($OriginHolder->getOrderStatus()->getId(), [OrderStatus::CANCEL, OrderStatus::RETURNED]);
    }

    /**
     * 利用ポイントが会員の保有ポイントから減算されている受注ステータスかどうかを返す.
     */
    private function isPointUsed(OrderStatus $OrderStatus): bool
    {
        return in_array($OrderStatus->getId(), [
            OrderStatus::NEW,
            OrderStatus::IN_PROGRESS,
            OrderStatus::DELIVERED,
            OrderStatus::PAID,
        ]);
    }

    /**
     * 利用ポイントの差を計算する
     * この差が新規利用ポイントとなる
     *
     * 使用ポイントが増えた場合プラスとなる
     * 50 -> 100 : 50
     * 100 -> 50 : -50
     */
    protected function getDiffOfUsePoint(ItemHolderInterface $itemHolder, PurchaseContext $context): string
    {
        if ($context->getOriginHolder()) {
            $fromUsePoint = $context->getOriginHolder()->getUsePoint();
        } else {
            $fromUsePoint = '0';
        }
        $toUsePoint = $itemHolder->getUsePoint();

        return bcsub((string) $toUsePoint, (string) $fromUsePoint);
    }
}
