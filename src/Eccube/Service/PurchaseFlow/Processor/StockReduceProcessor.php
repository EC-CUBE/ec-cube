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

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\PessimisticLockException;
use Doctrine\ORM\Query;
use Eccube\Entity\ItemHolderInterface;
use Eccube\Entity\Order;
use Eccube\Entity\ProductClass;
use Eccube\Entity\ProductStock;
use Eccube\Exception\ShoppingException;
use Eccube\Repository\ProductStockRepository;
use Eccube\Service\PurchaseFlow\PurchaseContext;

/**
 * 在庫制御.
 */
class StockReduceProcessor extends AbstractPurchaseProcessor
{
    /**
     * StockReduceProcessor constructor.
     */
    public function __construct(protected ProductStockRepository $productStockRepository, protected EntityManagerInterface $entityManager)
    {
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function prepare(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        // 在庫を減らす
        $this->eachProductOrderItems($itemHolder, fn ($currentStock, $itemQuantity) => bcsub((string) $currentStock, (string) $itemQuantity));
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function rollback(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        // 在庫を戻す
        $this->eachProductOrderItems($itemHolder, fn ($currentStock, $itemQuantity) => bcadd((string) $currentStock, (string) $itemQuantity));
    }

    /**
     * @param ItemHolderInterface $itemHolder 受注 or カート
     * @param callable $callback 在庫数を計算するコールバック関数
     *
     * @throws ShoppingException 在庫切れの場合
     * @throws OptimisticLockException
     * @throws PessimisticLockException
     */
    private function eachProductOrderItems(ItemHolderInterface $itemHolder, callable $callback): void
    {
        // Order以外の場合は何もしない
        if (!$itemHolder instanceof Order) {
            return;
        }

        foreach ($itemHolder->getProductOrderItems() as $item) {
            // 在庫が無制限かチェックし、制限ありなら在庫数をチェック
            if (!$item->getProductClass()->isStockUnlimited()) {
                // 在庫チェックあり
                /** @var ProductStock $productStock */
                $productStock = $item->getProductClass()->getProductStock();
                $ProductClass = $item->getProductClass();
                if ($productStock->getProductClassId() === null) {
                    $this->lockAndRefresh($productStock, $ProductClass);
                    $productStock->setProductClassId($ProductClass->getId());
                }
                $stock = $callback($productStock->getStock(), $item->getQuantity());
                if ($stock < 0) {
                    throw new ShoppingException(trans('purchase_flow.over_stock', ['%name%' => $ProductClass->formattedProductName()]));
                }
                $productStock->setStock($stock);
            }
        }
    }

    /**
     * 在庫の行をロックし, ロックした読み取りの値で読み直す.
     *
     * - ロックと読み直しを 1 つの SELECT ... FOR UPDATE で行う. ロックの後に通常の SELECT で読み直すと,
     *   MySQL の REPEATABLE READ ではトランザクション内で最初に読んだ時点の値が返り, 他の購入の減算を上書きする
     * - 読み込んだ後に在庫の行が削除されていた場合 (在庫の重複行の統合等) は例外とする.
     *   そのまま更新すると UPDATE が 0 件で終わり, 在庫の減算が失われるため
     *
     * @throws ShoppingException 在庫の行が削除されていた場合
     */
    private function lockAndRefresh(ProductStock $productStock, ProductClass $ProductClass): void
    {
        $locked = $this->entityManager->createQueryBuilder()
            ->select('ps')
            ->from(ProductStock::class, 'ps')
            ->where('ps.id = :id')
            ->setParameter('id', $productStock->getId())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if ($locked === null) {
            log_warning('[在庫制御] 在庫の行が削除されていたため, 処理を中断します.', [
                'product_class_id' => $ProductClass->getId(),
                'product_stock_id' => $productStock->getId(),
            ]);

            throw new ShoppingException(trans('purchase_flow.product_stock_changed', ['%name%' => $ProductClass->formattedProductName()]));
        }
    }
}
