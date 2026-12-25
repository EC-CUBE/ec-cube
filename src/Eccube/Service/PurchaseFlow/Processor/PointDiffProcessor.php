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

        // 所有ポイント < 新規利用ポイント
        $Customer = $itemHolder->getCustomer();
        if ($diffUsePoint > 0 && $Customer->getPoint() < $diffUsePoint) {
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
        if (!$this->supports($itemHolder, $context)) {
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
        if (!$this->supports($itemHolder, $context)) {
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
