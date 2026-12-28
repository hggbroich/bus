<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the right to create and delete to API tokens';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_access_token ADD can_create_and_delete TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_access_token DROP can_create_and_delete');
    }
}
