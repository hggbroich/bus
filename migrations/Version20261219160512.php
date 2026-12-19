<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A student gets one order per school year. Existing duplicates must be resolved by hand first, as only the school
 * knows which order counts.
 */
final class Version20261219160512 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allows one order per student and school year';
    }

    public function up(Schema $schema): void
    {
        $duplicates = $this->connection->fetchAllAssociative('SELECT s.external_id, o.school_year, GROUP_CONCAT(o.id ORDER BY o.id SEPARATOR \', \') AS orders FROM `order` o JOIN student s ON s.id = o.student_id GROUP BY o.student_id, s.external_id, o.school_year HAVING COUNT(*) > 1 ORDER BY s.external_id, o.school_year');
        $this->abortIf(count($duplicates) > 0, sprintf(
            'Students with more than one order per school year: %s. Remove or correct these orders before migrating.',
            implode('; ', array_map(fn(array $row): string => sprintf('%s in %d (orders %s)', $row['external_id'], $row['school_year'], $row['orders']), $duplicates))
        ));

        $this->addSql('CREATE UNIQUE INDEX UNIQ_F5299398CB944F1AFAAAACDA ON `order` (student_id, school_year)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_F5299398CB944F1AFAAAACDA ON `order`');
    }
}
