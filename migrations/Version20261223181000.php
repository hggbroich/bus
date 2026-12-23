<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223181000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allows students without an email address';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE student CHANGE email email VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE student SET email = CONCAT(external_id, '@example.invalid') WHERE email IS NULL");
        $this->addSql('ALTER TABLE student CHANGE email email VARCHAR(255) NOT NULL');
    }
}
