<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217213822 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE messenger_processed_messages ADD message_id VARCHAR(255) DEFAULT NULL, ADD correlation_id VARCHAR(255) DEFAULT NULL, ADD causation_id VARCHAR(255) DEFAULT NULL, ADD input JSON DEFAULT NULL, CHANGE description description LONGTEXT DEFAULT NULL, CHANGE memory_usage memory_usage BIGINT NOT NULL');
        $this->addSql('CREATE INDEX IDX_957F7193537A1329 ON messenger_processed_messages (message_id)');
        $this->addSql('CREATE INDEX IDX_957F71939924E382 ON messenger_processed_messages (correlation_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX IDX_957F7193537A1329 ON messenger_processed_messages');
        $this->addSql('DROP INDEX IDX_957F71939924E382 ON messenger_processed_messages');
        $this->addSql('ALTER TABLE messenger_processed_messages DROP message_id, DROP correlation_id, DROP causation_id, DROP input, CHANGE description description VARCHAR(255) DEFAULT NULL, CHANGE memory_usage memory_usage INT NOT NULL');
    }
}
