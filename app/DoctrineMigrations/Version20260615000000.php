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

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Eccube\Entity\Master\RefundRequestStatus;

/**
 * 返品申請機能の初期データを既存環境へ投入する.
 *
 * - mtb_refund_request_status（返品申請ステータス・マスタ）
 * - dtb_mail_template（管理者向け返品申請通知メール）
 * - dtb_csv（商品CSV出力項目 refund_allowed）
 *
 * テーブル自体は Entity 属性＋schema:update で反映されるため、ここでは INSERT のみを扱う。
 * PostgreSQL では、dtb_mail_template / dtb_csv とも、採番の前にシーケンスを MAX(id) に合わせる。
 */
final class Version20260615000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $lang = env('ECCUBE_LOCALE');

        // mtb_refund_request_status
        $statuses = [
            RefundRequestStatus::NEW => $lang === 'en' ? 'New' : '新規申請',
            RefundRequestStatus::PROCESSING => $lang === 'en' ? 'Processing' : '処理中',
            RefundRequestStatus::ACCEPTED => $lang === 'en' ? 'Accepted' : '承認済',
            RefundRequestStatus::DECLINED => $lang === 'en' ? 'Declined' : '却下',
            RefundRequestStatus::INFO_REQUESTED => $lang === 'en' ? 'Information Requested' : '追加情報依頼',
        ];
        $sortNo = 0;
        foreach ($statuses as $id => $name) {
            $exists = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM mtb_refund_request_status WHERE id = :id',
                ['id' => $id]
            );
            if ($exists == 0) {
                $this->addSql(
                    "INSERT INTO mtb_refund_request_status (id, name, sort_no, discriminator_type) VALUES (?, ?, ?, 'refundrequeststatus')",
                    [$id, $name, $sortNo]
                );
            }
            $sortNo++;
        }

        // dtb_mail_template（管理者向け返品申請通知メール）
        // 4.3 以前にメールテンプレートを追加した環境では id=10 が使用済みのため、ID は採番に任せる
        $mailExists = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM dtb_mail_template WHERE file_name = 'Mail/refund_request_notify.twig'"
        );
        if ($mailExists == 0) {
            // プラグイン・データ移行・手作業の SQL が ID を指定して INSERT し setval していないと、PostgreSQL では
            // シーケンスが MAX(id) より遅れ、この INSERT が主キー重複で失敗する。
            // Version20261005000000 の補正はこの後に走るため間に合わず、ここで先に合わせる
            if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $this->addSql("SELECT setval(pg_get_serial_sequence('dtb_mail_template', 'id'), (SELECT COALESCE(MAX(id), 0) + 1 FROM dtb_mail_template), false)");
            }
            $name = $lang === 'en' ? 'Refund Request Notification' : '返品申請通知メール';
            $subject = $lang === 'en' ? 'A refund request has been submitted' : '返品申請を受け付けました';
            $this->addSql(
                'INSERT INTO dtb_mail_template (creator_id, name, file_name, mail_subject, deletable, create_date, update_date, discriminator_type) '
                ."VALUES (null, ?, 'Mail/refund_request_notify.twig', ?, false, '2017-03-07 10:14:52', '2017-03-07 10:14:52', 'mailtemplate')",
                [$name, $subject]
            );
        }

        // dtb_csv（商品CSV出力項目 refund_allowed）
        // プラグインなどが CSV 項目を追加した環境では id=217 が使用済みのことがあるため、ID は採番に任せる。
        // entity_name は「\」の数が投入経路によって異なるため、LIKE で照合する
        $csvExists = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM dtb_csv WHERE csv_type_id = 1 AND entity_name LIKE 'Eccube%Entity%Product' AND field_name = 'refund_allowed'"
        );
        if ($csvExists == 0) {
            // dtb_mail_template と同じ理由で、採番の前にシーケンスを合わせる
            if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $this->addSql("SELECT setval(pg_get_serial_sequence('dtb_csv', 'id'), (SELECT COALESCE(MAX(id), 0) + 1 FROM dtb_csv), false)");
            }
            $dispName = $lang === 'en' ? 'Refund Allowed Flag' : '返品許可フラグ';
            // entity_name を SQL に直接書くと、MySQL は「\E」を「E」と解釈してクラス名が壊れるため、パラメータで渡す
            $this->addSql(
                'INSERT INTO dtb_csv (csv_type_id, creator_id, entity_name, field_name, reference_field_name, disp_name, sort_no, enabled, create_date, update_date, discriminator_type) '
                ."VALUES (1, null, ?, 'refund_allowed', null, ?, 33, false, '2017-03-07 10:14:00', '2017-03-07 10:14:00', 'csv')",
                ['Eccube\\\\Entity\\\\Product', $dispName]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM dtb_csv WHERE csv_type_id = 1 AND entity_name LIKE 'Eccube%Entity%Product' AND field_name = 'refund_allowed'");
        $this->addSql("DELETE FROM dtb_mail_template WHERE file_name = 'Mail/refund_request_notify.twig'");
        $this->addSql("DELETE FROM mtb_refund_request_status WHERE id IN (1, 2, 3, 4, 5) AND discriminator_type = 'refundrequeststatus'");
    }
}
