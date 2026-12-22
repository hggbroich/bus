<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

final class Version20261218090000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Removes the school of siblings at this school, as only siblings at other schools have one';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE student_sibling SET school_id = NULL WHERE student_at_school_id IS NOT NULL');
    }

    #[Override]
    public function down(Schema $schema): void
    {
    }
}
