<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Marks orders that were continued';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` ADD continued_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP continued_at');
    }
}
