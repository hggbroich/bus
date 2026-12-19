<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * All orders placed so far belong to the school year 2026/27, which is also the school year parents order for until
 * the settings move on. Queued continuations would fail afterwards, as their messages carry no school year yet.
 */
final class Version20261219114332 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the school year to orders and assigns 2026/27 to all existing orders and to the settings';
    }

    public function up(Schema $schema): void
    {
        $queued = (int)$this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE body LIKE '%ContinueOrderMessage%'");
        $this->abortIf($queued > 0, 'Continuations are still queued. Wait until they are handled and remove failed ones before migrating.');

        $this->addSql('ALTER TABLE `order` ADD school_year INT DEFAULT NULL');
        $this->addSql('UPDATE `order` SET school_year = 2026');
        $this->addSql('ALTER TABLE `order` MODIFY school_year INT NOT NULL');
        $this->addSql("UPDATE setting SET `data` = JSON_SET(`data`, '$.schoolYear', 2026) WHERE `key` = 'order' AND `data` IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP school_year');
        $this->addSql("UPDATE setting SET `data` = JSON_REMOVE(`data`, '$.schoolYear') WHERE `key` = 'order' AND `data` IS NOT NULL");
    }
}
