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

namespace Eccube\Tests\DoctrineMigrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20260615000000;
use Eccube\Entity\Csv;
use Eccube\Entity\Master\CsvType;
use Eccube\Entity\Product;
use Eccube\Service\CsvExportService;
use Eccube\Tests\EccubeTestCase;
use Psr\Log\NullLogger;

// DoctrineMigrations 名前空間は composer の autoload に含まれないため直接読み込む
require_once __DIR__.'/../../../../app/DoctrineMigrations/Version20260615000000.php';

final class Version20260615000000Test extends EccubeTestCase
{
    private const TABLES = ['dtb_mail_template', 'dtb_csv'];

    private ?Connection $conn = null;

    /**
     * テーブルごとの、テスト開始時の MAX(id)+1。tearDown でシーケンスをこれより前に戻さないために記録する
     *
     * @var array<string, int>|null
     */
    private ?array $nextIds = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn = $this->entityManager->getConnection();
        foreach (self::TABLES as $table) {
            $this->nextIds[$table] = (int) $this->conn->fetchOne(sprintf('SELECT COALESCE(MAX(id), 0) + 1 FROM %s', $table));
        }
    }

    protected function tearDown(): void
    {
        // setval はトランザクションのロールバック対象外のため、後続テストの採番を壊さないよう戻す。
        // テスト中の変更はこの後のロールバックで取り消されるので、テスト開始時の MAX(id)+1 を下回らないようにする
        if ($this->conn !== null && $this->conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            foreach (self::TABLES as $table) {
                $this->conn->executeQuery(
                    sprintf("SELECT setval(pg_get_serial_sequence('%1\$s', 'id'), GREATEST(:next, (SELECT COALESCE(MAX(id), 0) + 1 FROM %1\$s)), false)", $table),
                    ['next' => $this->nextIds[$table] ?? 1]
                );
            }
        }
        parent::tearDown();
    }

    public function testInsertsMailTemplateWhenMissing(): void
    {
        // 返品申請テンプレートが未投入の環境を再現する。ID は指定せず採番に任せるため、全 DB で確かめる
        $this->conn->executeStatement("DELETE FROM dtb_mail_template WHERE file_name = 'Mail/refund_request_notify.twig'");
        if ($this->conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // PostgreSQL では、ID 指定の INSERT 後に setval されずシーケンスが MAX(id) より遅れた状態にする。
            // MySQL / SQLite は ID 指定の INSERT でも採番が追随するため、この遅れは起きない
            $this->conn->executeQuery("SELECT setval(pg_get_serial_sequence('dtb_mail_template', 'id'), 1, false)");
        }

        $this->runUp();

        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_mail_template WHERE file_name = 'Mail/refund_request_notify.twig'");
        $this->assertSame(1, (int) $count);
    }

    public function testInsertsMailTemplateWhenItsIdIsUsedByAnotherTemplate(): void
    {
        // 4.3 以前にメールテンプレートを追加し、返品申請テンプレートの ID（fixture では 10）が別のテンプレートで使用済みの環境を再現する
        $this->conn->executeStatement("UPDATE dtb_mail_template SET file_name = 'Mail/shop_custom.twig' WHERE file_name = 'Mail/refund_request_notify.twig'");

        $this->runUp();

        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_mail_template WHERE file_name = 'Mail/refund_request_notify.twig'");
        $this->assertSame(1, (int) $count);
        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_mail_template WHERE file_name = 'Mail/shop_custom.twig'");
        $this->assertSame(1, (int) $count, '使用済みの ID のテンプレートを上書きしない');
    }

    public function testInsertsCsvWhenItsIdIsUsedByAnotherRow(): void
    {
        // プラグインが CSV 項目を追加し、refund_allowed の ID（fixture では 217）が別の項目で使用済みの環境を再現する
        $this->conn->executeStatement("UPDATE dtb_csv SET entity_name = 'Plugin', field_name = 'plugin_field' WHERE id = 217");
        if ($this->conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->conn->executeQuery("SELECT setval(pg_get_serial_sequence('dtb_csv', 'id'), 1, false)");
        }

        $this->runUp();

        $this->assertRefundAllowedCsvIsExportable();
        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_csv WHERE id = 217 AND field_name = 'plugin_field'");
        $this->assertSame(1, (int) $count, '使用済みの ID の項目を上書きしない');
    }

    public function testUpDoesNotInsertCsvWhenItExists(): void
    {
        $this->runUp();

        $this->assertRefundAllowedCsvIsExportable();
    }

    public function testDownDeletesOnlyRefundAllowedCsv(): void
    {
        // up() が 217 以外の ID で追加した行も削除し、217 を使っている別の項目は残す
        $this->conn->executeStatement("UPDATE dtb_csv SET entity_name = 'Plugin', field_name = 'plugin_field' WHERE id = 217");
        $this->runUp();

        $migration = new Version20260615000000($this->conn, new NullLogger());
        $migration->down(new Schema());
        $this->executeSql($migration);

        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_csv WHERE field_name = 'refund_allowed'");
        $this->assertSame(0, (int) $count);
        $count = $this->conn->fetchOne("SELECT COUNT(*) FROM dtb_csv WHERE id = 217 AND field_name = 'plugin_field'");
        $this->assertSame(1, (int) $count);
    }

    /**
     * 登録された refund_allowed の行が 1 件で、CSV 出力で値を取り出せることを確かめる.
     */
    private function assertRefundAllowedCsvIsExportable(): void
    {
        $this->entityManager->clear();
        $csvs = $this->entityManager->getRepository(Csv::class)->findBy(['CsvType' => CsvType::CSV_TYPE_PRODUCT, 'field_name' => 'refund_allowed']);
        $this->assertCount(1, $csvs);

        $service = static::getContainer()->get(CsvExportService::class);
        $this->assertSame('1', $service->getData($csvs[0], new Product()), 'entity_name が Product のクラス名と一致しない');
    }

    private function runUp(): void
    {
        $migration = new Version20260615000000($this->conn, new NullLogger());
        $migration->up(new Schema());
        $this->executeSql($migration);
    }

    private function executeSql(Version20260615000000 $migration): void
    {
        // 失敗してもトランザクションを使える状態に戻し、tearDown の setval を実行できるようにする（savepoint まで戻す）
        $this->conn->beginTransaction();
        try {
            foreach ($migration->getSql() as $query) {
                $this->conn->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }
}
