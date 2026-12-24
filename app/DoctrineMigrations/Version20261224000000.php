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

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * 管理画面で保存したことにより削除可能になったシステム用メールテンプレートを, 削除不可に戻す (#7053).
 *
 * ユーザーが作成したテンプレートは file_name が重複しないため, 対象にならない.
 */
final class Version20261224000000 extends AbstractMigration
{
    public const NAME = 'dtb_mail_template';

    public function up(Schema $schema): void
    {
        // deletable 列が無い環境では, schema:update が既定値 false で列を追加するため補正は不要
        if (!$schema->hasTable(self::NAME) || !$schema->getTable(self::NAME)->hasColumn('deletable')) {
            return;
        }

        $this->addSql("UPDATE dtb_mail_template SET deletable = false WHERE deletable = true AND file_name IN (
            'Mail/order.twig',
            'Mail/entry_confirm.twig',
            'Mail/entry_complete.twig',
            'Mail/customer_withdraw_mail.twig',
            'Mail/contact_mail.twig',
            'Mail/forgot_mail.twig',
            'Mail/reset_complete_mail.twig',
            'Mail/shipping_notify.twig',
            'Mail/customer_change_notify.twig',
            'Mail/refund_request_notify.twig'
        )");
    }

    public function down(Schema $schema): void
    {
        // up() で戻した行と, もともと削除不可だった行を区別できない
        $this->throwIrreversibleMigrationException('システム用メールテンプレートの削除可否の補正のため down は非対応です.');
    }
}
