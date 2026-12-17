<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217212945 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE log CHANGE details details JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE messenger_processed_messages CHANGE dispatched_at dispatched_at DATETIME NOT NULL, CHANGE received_at received_at DATETIME NOT NULL, CHANGE finished_at finished_at DATETIME NOT NULL, CHANGE results results JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE `order` CHANGE confirmations confirmations JSON NOT NULL');
        $this->addSql('ALTER TABLE setting CHANGE data `data` JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE user CHANGE idp_identifier idp_identifier BINARY(16) NOT NULL, CHANGE roles roles JSON NOT NULL');
        $this->addSql('ALTER TABLE messenger_messages CHANGE created_at created_at DATETIME NOT NULL, CHANGE available_at available_at DATETIME NOT NULL, CHANGE delivered_at delivered_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE log CHANGE details details JSON DEFAULT NULL COMMENT \'(DC2Type:json)\'');
        $this->addSql('ALTER TABLE messenger_messages CHANGE created_at created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE available_at available_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE delivered_at delivered_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE messenger_processed_messages CHANGE dispatched_at dispatched_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE received_at received_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE finished_at finished_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', CHANGE results results JSON DEFAULT NULL COMMENT \'(DC2Type:json)\'');
        $this->addSql('ALTER TABLE `order` CHANGE confirmations confirmations JSON NOT NULL COMMENT \'(DC2Type:json)\'');
        $this->addSql('ALTER TABLE setting CHANGE `data` data JSON DEFAULT NULL COMMENT \'(DC2Type:json)\'');
        $this->addSql('ALTER TABLE user CHANGE idp_identifier idp_identifier BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid)\', CHANGE roles roles JSON NOT NULL COMMENT \'(DC2Type:json)\'');
    }
}
