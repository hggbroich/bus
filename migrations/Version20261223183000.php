<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223183000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allows excluding orders from the continuation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD excluded_from_continuation TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP excluded_from_continuation');
    }
}
