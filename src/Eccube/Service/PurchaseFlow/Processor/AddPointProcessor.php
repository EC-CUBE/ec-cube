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

use Eccube\Entity\BaseInfo;
use Eccube\Entity\ItemHolderInterface;
use Eccube\Entity\ItemInterface;
use Eccube\Entity\Order;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Service\PurchaseFlow\ItemHolderPostValidator;
use Eccube\Service\PurchaseFlow\PurchaseContext;

/**
 * 加算ポイント.
 */
class AddPointProcessor extends ItemHolderPostValidator
{
    protected BaseInfo $BaseInfo;

    /**
     * AddPointProcessor constructor.
     */
    public function __construct(BaseInfoRepository $baseInfoRepository)
    {
        $this->BaseInfo = $baseInfoRepository->get();
    }

    #[\Override]
    public function validate(ItemHolderInterface $itemHolder, PurchaseContext $context): void
    {
        if (!$this->supports($itemHolder)) {
            return;
        }

        // 付与ポイントを計算
        $addPoint = $this->calculateAddPoint($itemHolder);
        $itemHolder->setAddPoint($addPoint);
    }

    /**
     * 付与ポイントを計算.
     */
    private function calculateAddPoint(ItemHolderInterface $itemHolder): string
    {
        $basicPointRate = $this->BaseInfo->getBasicPointRate();

        // 明細ごとのポイントを集計
        $totalPoint = array_reduce($itemHolder->getItems()->toArray(),
            function ($carry, ItemInterface $item) use ($basicPointRate) {
                $pointRate = $item->getPointRate() ?: null;

                $pointRate ??= $basicPointRate;

                // TODO: ポイントは税抜き分しか割引されない、ポイント明細は税抜きのままでいいのか？
                if (!$item->isPoint() && !$item->isProduct() && !$item->isDiscount()) {
                    return $carry;
                }

                // ポイント = round(単価 * ポイント付与率) * 数量
                // 1 個あたりのポイントを丸めてから数量を掛ける. 数量を掛けてから丸めると, 端数の扱いが 4.3 以前と変わる.
                $unitPoint = (string) round((float) bcdiv(bcmul((string) $item->getPrice(), $pointRate, 2), '100', 4));
                $point = bcmul($unitPoint, $item->getQuantity(), 0);

                return bcadd($carry, $point);
            }, '0');

        return bccomp($totalPoint, '0') < 0 ? '0' : $totalPoint;
    }

    /**
     * Processorが実行出来るかどうかを返す.
     *
     * 以下を満たす場合に実行できる.
     *
     * - ポイント設定が有効であること.
     * - $itemHolderがOrderエンティティであること.
     * - 会員のOrderであること.
     */
    private function supports(ItemHolderInterface $itemHolder): bool
    {
        if (!$this->BaseInfo->isOptionPoint()) {
            return false;
        }

        if (!$itemHolder instanceof Order) {
            return false;
        }

        if (!$itemHolder->getCustomer()) {
            return false;
        }

        return true;
    }
}
