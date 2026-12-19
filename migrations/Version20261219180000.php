<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Orders placed while their distances were integers lack the decimals, and the export for the district government takes
 * the distances from the order. The student still has them, but after a move they belong to another route.
 */
final class Version20261219180000 extends AbstractMigration
{
    private const string SameAddress = "o.street = s.street AND o.city = s.city"
        . " AND (COALESCE(o.house_number, '') = '' OR COALESCE(s.house_number, '') = '' OR o.house_number = s.house_number)"
        . " AND (o.plz IS NULL OR s.plz IS NULL OR o.plz = s.plz)";

    public function getDescription(): string
    {
        return 'Adds the missing decimals to the distances of orders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE `order` o JOIN student s ON s.id = o.student_id SET o.confirmed_distance_to_school = s.confirmed_distance_to_school WHERE o.confirmed_distance_to_school = FLOOR(s.confirmed_distance_to_school) AND ' . self::SameAddress);
        $this->addSql('UPDATE `order` o JOIN student s ON s.id = o.student_id SET o.confirmed_distance_to_public_school = s.confirmed_distance_to_public_school WHERE o.confirmed_distance_to_public_school = FLOOR(s.confirmed_distance_to_public_school) AND o.public_school_id <=> s.public_school_id AND ' . self::SameAddress);
    }

    public function down(Schema $schema): void
    {
        // The decimals are correct in the former schema as well
    }
}
