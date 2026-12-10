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

namespace Eccube\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * 在庫数の正典 (dtb_product_stock.stock) と dtb_product_class の整合を取る.
 *
 * 在庫数は 4.3 まで dtb_product_class.stock と dtb_product_stock.stock に二重に保持されていた.
 * 4.4 で dtb_product_class.stock (旧列) はマッピングから外れる.
 * 旧列はスキーマ更新では削除せず (LegacyProductClassStockColumnSubscriber),
 * マイグレーションで dtb_product_stock を補完してから削除する.
 */
class ProductStockSynchronizer
{
    private const PRODUCT_CLASS_TABLE = 'dtb_product_class';

    private const LEGACY_STOCK_COLUMN = 'stock';

    private const IN_STOCK_COLUMN = 'in_stock';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * 旧列 dtb_product_class.stock が残っているかどうか.
     */
    public function hasLegacyStockColumn(): bool
    {
        return in_array(self::LEGACY_STOCK_COLUMN, $this->getProductClassColumns(), true);
    }

    /**
     * 在庫の整合を診断する. DB は変更しない.
     *
     * - missing: dtb_product_stock の行が無い規格の ID
     * - duplicated: dtb_product_stock の行が重複している規格の ID
     * - in_stock_mismatched: in_stock が在庫数と合っていない規格の ID (in_stock 列が無い場合は null)
     * - legacy_mismatched: 旧列と dtb_product_stock の値がずれている規格 (旧列が無い場合は null)
     *
     * @return array{
     *     missing: list<int>,
     *     duplicated: list<int>,
     *     in_stock_mismatched: list<int>|null,
     *     legacy_mismatched: list<array{product_class_id: int, product_class_stock: string|null, product_stock_stock: string|null}>|null
     * }
     */
    public function diagnose(): array
    {
        $columns = $this->getProductClassColumns();

        $inStockMismatched = null;
        if (in_array(self::IN_STOCK_COLUMN, $columns, true)) {
            $inStockMismatched = array_map(intval(...), $this->connection->fetchFirstColumn(
                'SELECT pc.id FROM dtb_product_class pc WHERE pc.in_stock <> '.$this->inStockExpression('pc').' ORDER BY pc.id'
            ));
        }

        $legacyMismatched = null;
        if (in_array(self::LEGACY_STOCK_COLUMN, $columns, true)) {
            $legacyMismatched = array_map(fn (array $row): array => [
                'product_class_id' => (int) $row['id'],
                'product_class_stock' => $row['product_class_stock'] === null ? null : (string) $row['product_class_stock'],
                'product_stock_stock' => $row['product_stock_stock'] === null ? null : (string) $row['product_stock_stock'],
            ], $this->findLegacyMismatched($this->connection));
        }

        return [
            'missing' => array_map(fn (array $row): int => (int) $row['id'], $this->findMissing($this->connection)),
            'duplicated' => array_map(fn (array $row): int => (int) $row['id'], $this->findDuplicated($this->connection)),
            'in_stock_mismatched' => $inStockMismatched,
            'legacy_mismatched' => $legacyMismatched,
        ];
    }

    /**
     * 在庫の不整合を修復する.
     *
     * 旧列が残っている場合は syncFromLegacyStockColumn() で補完する. 旧列が無い場合は次のとおり補完する.
     * - dtb_product_stock の行が無い規格は, 在庫数 0 (在庫無制限なら null) で作成する
     * - dtb_product_stock の行が重複している規格は, 最も少ない在庫数で 1 行にまとめる (売り越しを防ぐため)
     *
     * 最後に, 同じトランザクションで in_stock を再計算する.
     *
     * @param bool $preferLegacy 旧列と値がずれている場合に旧列の値を採用するかどうか
     *
     * @return array{created: int, deduplicated: int, mismatched: int, overwritten: int, in_stock_updated: int}
     */
    public function repair(bool $preferLegacy = false): array
    {
        $hasLegacy = $this->hasLegacyStockColumn();

        // 補完と in_stock の再計算を同じトランザクションで行い, 在庫数と在庫の有無が食い違ったまま残らないようにする
        $result = $this->connection->transactional(function (Connection $conn) use ($hasLegacy, $preferLegacy): array {
            if ($hasLegacy) {
                $result = $this->syncFromLegacyStockColumn($preferLegacy);
            } else {
                $result = ['created' => 0, 'deduplicated' => 0, 'mismatched' => 0, 'overwritten' => 0];
                foreach ($this->findMissing($conn) as $row) {
                    $this->insertProductStock($conn, (int) $row['id'], $this->isTrue($row['stock_unlimited']) ? null : '0');
                    $result['created']++;
                }

                foreach ($this->findDuplicated($conn) as $row) {
                    if ($this->mergeDuplicatedProductStocks($conn, (int) $row['id'])) {
                        $result['deduplicated']++;
                    }
                }
            }

            $result['in_stock_updated'] = $this->recalculateInStock();

            return $result;
        });

        if (!$hasLegacy && ($result['created'] > 0 || $result['deduplicated'] > 0)) {
            log_info('[ProductStockSynchronizer] dtb_product_stock を補完しました', $result);
        }

        return $result;
    }

    /**
     * 旧列 dtb_product_class.stock から dtb_product_stock を補完する.
     *
     * - dtb_product_stock の行が無い規格は, 旧列の値で行を作成する
     * - dtb_product_stock の行が重複している規格は, $preferLegacy によらず旧列の値で 1 行にまとめる
     *   (Version20230928014611 と同じ扱い). 4.3 までは購入・管理画面とも旧列と dtb_product_stock の両方へ書き込むが,
     *   重複行は読み込まれた 1 行だけが更新され残りは古い値のまま残るため, 最新の値を持つのは旧列である
     * - 値がずれている規格 (行が 1 行だけの規格) は dtb_product_stock を正とし, ずれをログに残す.
     *   $preferLegacy が true の場合は旧列の値で dtb_product_stock を上書きする
     *
     * 旧列が存在しない場合は何もしない.
     *
     * @return array{created: int, deduplicated: int, mismatched: int, overwritten: int}
     */
    public function syncFromLegacyStockColumn(bool $preferLegacy = false): array
    {
        $result = ['created' => 0, 'deduplicated' => 0, 'mismatched' => 0, 'overwritten' => 0];

        if (!$this->hasLegacyStockColumn()) {
            return $result;
        }

        $this->connection->transactional(function (Connection $conn) use (&$result, $preferLegacy): void {
            $result['created'] = (int) $conn->fetchOne(
                'SELECT COUNT(*) FROM dtb_product_class pc
                  WHERE NOT EXISTS (SELECT 1 FROM dtb_product_stock ps WHERE ps.product_class_id = pc.id)'
            );
            $result['deduplicated'] = (int) $conn->fetchOne(
                'SELECT COUNT(*) FROM (SELECT product_class_id FROM dtb_product_stock
                  WHERE product_class_id IS NOT NULL GROUP BY product_class_id HAVING COUNT(*) > 1) duplicated'
            );
            if ($preferLegacy) {
                $result['overwritten'] = $this->overwriteWithLegacyStock($conn);
            } else {
                $result['mismatched'] = $this->logLegacyStockMismatches();
            }

            foreach ($this->getSyncFromLegacyStockColumnSql() as $sql) {
                $conn->executeStatement($sql);
            }
        });

        if ($result['created'] > 0 || $result['deduplicated'] > 0) {
            log_info('[ProductStockSynchronizer] dtb_product_stock を補完しました', $result);
        }

        return $result;
    }

    /**
     * 旧列 dtb_product_class.stock から dtb_product_stock を補完する SQL を返す.
     *
     * データを読まずに SQL だけで完結させる. マイグレーションの --dry-run / --write-sql でも同じ処理を出力するため.
     * 旧列が存在することを前提とする.
     *
     * @return list<string>
     */
    public function getSyncFromLegacyStockColumnSql(): array
    {
        // 在庫無制限時は null
        $legacyStock = 'CASE WHEN pc.stock_unlimited THEN NULL ELSE pc.stock END';

        return [
            // 重複行を旧列の値にそろえる
            // (MySQL は更新対象のテーブルをサブクエリで直接参照できないため, 集計した派生テーブルを経由する)
            'UPDATE dtb_product_stock
                SET stock = (SELECT '.$legacyStock.' FROM dtb_product_class pc WHERE pc.id = dtb_product_stock.product_class_id),
                    update_date = CURRENT_TIMESTAMP
              WHERE product_class_id IN (
                    SELECT product_class_id FROM (
                        SELECT product_class_id FROM dtb_product_stock
                         WHERE product_class_id IS NOT NULL GROUP BY product_class_id HAVING COUNT(*) > 1
                    ) duplicated
              )',
            // 重複行を 1 行にまとめる
            'DELETE FROM dtb_product_stock
              WHERE product_class_id IS NOT NULL
                AND id NOT IN (
                    SELECT id FROM (
                        SELECT MIN(id) AS id FROM dtb_product_stock
                         WHERE product_class_id IS NOT NULL GROUP BY product_class_id
                    ) kept
                )',
            // 行の無い規格は旧列の値で作成する
            'INSERT INTO dtb_product_stock (product_class_id, creator_id, stock, create_date, update_date, discriminator_type)
             SELECT pc.id, NULL, '.$legacyStock.', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, \'productstock\'
               FROM dtb_product_class pc
              WHERE NOT EXISTS (SELECT 1 FROM dtb_product_stock ps WHERE ps.product_class_id = pc.id)',
        ];
    }

    /**
     * 旧列 dtb_product_class.stock と dtb_product_stock.stock のずれをログに残す. DB は変更しない.
     *
     * 重複行のある規格は, 補完で旧列の値にそろえるため対象外とする.
     * 旧列が存在することを前提とする.
     *
     * @return int ずれている規格の数
     */
    public function logLegacyStockMismatches(): int
    {
        $mismatched = $this->findLegacyMismatched($this->connection);
        foreach ($mismatched as $row) {
            log_warning('[ProductStockSynchronizer] dtb_product_class.stock と dtb_product_stock.stock がずれているため dtb_product_stock を正とします', [
                'product_class_id' => (int) $row['id'],
                'dtb_product_class.stock' => $row['product_class_stock'],
                'dtb_product_stock.stock' => $row['product_stock_stock'],
            ]);
        }

        return count($mismatched);
    }

    /**
     * 旧列 dtb_product_class.stock と値がずれている dtb_product_stock.stock を旧列の値で上書きする.
     *
     * 重複行のある規格は, 補完で旧列の値にそろえるため対象外とする.
     * 旧列が存在することを前提とする.
     *
     * @return int 上書きした規格の数
     */
    private function overwriteWithLegacyStock(Connection $conn): int
    {
        $mismatched = $this->findLegacyMismatched($conn);
        foreach ($mismatched as $row) {
            $conn->executeStatement(
                'UPDATE dtb_product_stock SET stock = ?, update_date = CURRENT_TIMESTAMP WHERE product_class_id = ?',
                [$row['product_class_stock'], (int) $row['id']]
            );
            log_warning('[ProductStockSynchronizer] dtb_product_class.stock の値で dtb_product_stock.stock を上書きしました', [
                'product_class_id' => (int) $row['id'],
                'dtb_product_class.stock' => $row['product_class_stock'],
                'dtb_product_stock.stock' => $row['product_stock_stock'],
            ]);
        }

        return count($mismatched);
    }

    /**
     * dtb_product_class.in_stock を dtb_product_stock.stock と在庫無制限フラグから再計算する.
     *
     * in_stock 列が存在しない場合は何もしない.
     *
     * @return int 更新した行数
     */
    public function recalculateInStock(): int
    {
        if (!in_array(self::IN_STOCK_COLUMN, $this->getProductClassColumns(), true)) {
            return 0;
        }

        return (int) $this->connection->executeStatement($this->getRecalculateInStockSql());
    }

    /**
     * dtb_product_class.in_stock を再計算する SQL を返す. 値が変わる行だけを更新する.
     *
     * in_stock 列が存在することを前提とする.
     */
    public function getRecalculateInStockSql(): string
    {
        $inStock = $this->inStockExpression('dtb_product_class');

        return 'UPDATE dtb_product_class SET in_stock = '.$inStock.' WHERE in_stock <> '.$inStock;
    }

    /**
     * @return list<string> dtb_product_class の列名 (小文字). テーブルが無い場合は空配列
     */
    private function getProductClassColumns(): array
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tableExists(self::PRODUCT_CLASS_TABLE)) {
            return [];
        }

        $columns = [];
        foreach ($schemaManager->introspectTableColumnsByUnquotedName(self::PRODUCT_CLASS_TABLE) as $column) {
            $columns[] = strtolower($column->getObjectName()->getIdentifier()->getValue());
        }

        return $columns;
    }

    /**
     * 在庫の有無 (在庫無制限, または在庫数が 1 以上) を求める SQL の式.
     *
     * @param string $productClass dtb_product_class を参照する名前 (テーブル名または別名)
     */
    private function inStockExpression(string $productClass): string
    {
        return '('.$productClass.'.stock_unlimited OR EXISTS (SELECT 1 FROM dtb_product_stock ps WHERE ps.product_class_id = '.$productClass.'.id AND ps.stock >= 1))';
    }

    /**
     * dtb_product_stock の行が無い規格.
     *
     * @return list<array<string, mixed>>
     */
    private function findMissing(Connection $conn): array
    {
        return $conn->fetchAllAssociative(
            'SELECT pc.id, pc.stock_unlimited FROM dtb_product_class pc
              WHERE NOT EXISTS (SELECT 1 FROM dtb_product_stock ps WHERE ps.product_class_id = pc.id)
              ORDER BY pc.id'
        );
    }

    /**
     * dtb_product_stock の行が重複している規格.
     *
     * @return list<array<string, mixed>>
     */
    private function findDuplicated(Connection $conn): array
    {
        return $conn->fetchAllAssociative(
            'SELECT pc.id FROM dtb_product_class pc
              WHERE (SELECT COUNT(*) FROM dtb_product_stock ps WHERE ps.product_class_id = pc.id) > 1
              ORDER BY pc.id'
        );
    }

    /**
     * 旧列と dtb_product_stock の値がずれている規格 (在庫無制限を除く). 重複行がある規格は除く.
     *
     * 旧列が存在することを前提とする.
     *
     * @return list<array<string, mixed>>
     */
    private function findLegacyMismatched(Connection $conn): array
    {
        return $conn->fetchAllAssociative(
            'SELECT pc.id, pc.stock AS product_class_stock, ps.stock AS product_stock_stock
               FROM dtb_product_class pc
               JOIN dtb_product_stock ps ON ps.product_class_id = pc.id
              WHERE pc.stock_unlimited = ?
                AND (SELECT COUNT(*) FROM dtb_product_stock ps2 WHERE ps2.product_class_id = pc.id) = 1
                AND (pc.stock <> ps.stock OR (pc.stock IS NULL AND ps.stock IS NOT NULL) OR (pc.stock IS NOT NULL AND ps.stock IS NULL))
              ORDER BY pc.id',
            [false],
            ['boolean']
        );
    }

    /**
     * 規格の重複した dtb_product_stock の行を, 最も少ない在庫数で 1 行にまとめる.
     *
     * 読み取りから書き込みまでの間に購入処理が在庫を減算しても失われないよう, 対象の行をロックしてから在庫数を読む.
     * 在庫無制限かどうかも, 在庫の行をロックした後に規格の行をロックして読み直す
     * (重複を検出してからロックするまでの間に, 管理画面で在庫無制限を外して在庫数を保存した場合に, 在庫数を失わないため).
     * ロックの順番は購入処理 (在庫の行 → in_stock を更新する規格の行) に合わせる.
     * 購入処理が保持する行 ID と食い違わないよう, 削除して作り直すのではなく ID が最も小さい行を残す
     * (マイグレーションの補完と同じ扱い).
     *
     * @return bool まとめた場合は true. ロックするまでの間に重複が解消されていた場合は false
     */
    private function mergeDuplicatedProductStocks(Connection $conn, int $productClassId): bool
    {
        // ロックした読み取りは最新の値を返す (MySQL の REPEATABLE READ でもトランザクション開始時のスナップショットを読まない)
        $rows = $this->forUpdate($conn, $conn->createQueryBuilder()
            ->select('id', 'stock')
            ->from('dtb_product_stock')
            ->where('product_class_id = :product_class_id')
            ->orderBy('id')
            ->setParameter('product_class_id', $productClassId))
            ->executeQuery()->fetchAllAssociative();
        if (count($rows) < 2) {
            return false;
        }

        $stockUnlimited = $this->forUpdate($conn, $conn->createQueryBuilder()
            ->select('stock_unlimited')
            ->from('dtb_product_class')
            ->where('id = :id')
            ->setParameter('id', $productClassId))
            ->executeQuery()->fetchOne();

        $stock = null;
        if (!$this->isTrue($stockUnlimited)) {
            foreach ($rows as $row) {
                if ($row['stock'] !== null && ($stock === null || $row['stock'] < $stock)) {
                    $stock = $row['stock'];
                }
            }
        }

        $keptId = (int) $rows[0]['id'];
        $conn->executeStatement(
            'UPDATE dtb_product_stock SET stock = ?, update_date = CURRENT_TIMESTAMP WHERE id = ?',
            [$stock === null ? null : (string) $stock, $keptId]
        );
        $conn->executeStatement('DELETE FROM dtb_product_stock WHERE product_class_id = ? AND id <> ?', [$productClassId, $keptId]);

        return true;
    }

    /**
     * 読み取った行をトランザクションの終わりまでロックする.
     *
     * SQLite は FOR UPDATE に対応しないため付けない. 書き込みは 1 接続に限られるため, 読み取り後の書き込みが他の書き込みを上書きすることはない.
     */
    private function forUpdate(Connection $conn, QueryBuilder $qb): QueryBuilder
    {
        if (!$conn->getDatabasePlatform() instanceof SQLitePlatform) {
            $qb->forUpdate();
        }

        return $qb;
    }

    /**
     * ドライバにより true / 1 / 't' のいずれかで返る真偽値を判定する.
     */
    private function isTrue(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function insertProductStock(Connection $conn, int $productClassId, ?string $stock): void
    {
        $now = new \DateTime();
        $conn->insert('dtb_product_stock', [
            'product_class_id' => $productClassId,
            'creator_id' => null,
            'stock' => $stock,
            'create_date' => $now,
            'update_date' => $now,
            'discriminator_type' => 'productstock',
        ], [
            'create_date' => 'datetimetz',
            'update_date' => 'datetimetz',
        ]);
    }
}
