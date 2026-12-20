<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Existing tokens are hashed, so they keep working. The hash cannot be turned back into the token.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stores API tokens as hash';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_BCC804C5B6A2DD68 ON api_access_token');
        $this->addSql('ALTER TABLE api_access_token CHANGE access_token access_token_hash VARCHAR(64) NOT NULL');
        $this->addSql('UPDATE api_access_token SET access_token_hash = SHA2(access_token_hash, 256)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BCC804C59982CF5B ON api_access_token (access_token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The tokens cannot be restored from their hash.');
    }
}
