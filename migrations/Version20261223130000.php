<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Without it, saving an unchanged form would change the distance and thereby reset its confirmation. A minimum distance
 * of 3.42 km would refuse a student whose distance becomes 3.4 km. The database rounds 3.45 down as long as it is a
 * floating point number, hence the decimal.
 */
final class Version20261223130000 extends AbstractMigration
{
    private const array Columns = [
        'student' => [ 'distance_to_public_school', 'confirmed_distance_to_public_school', 'distance_to_school', 'confirmed_distance_to_school' ],
        '`order`' => [ 'confirmed_distance_to_public_school', 'confirmed_distance_to_school' ]
    ];

    private const array Settings = [ 'minimumDistanceSekI', 'minimumDistanceSekII' ];

    public function getDescription(): string
    {
        return 'Rounds distances to one decimal place';
    }

    public function up(Schema $schema): void
    {
        foreach (self::Columns as $table => $columns) {
            foreach ($columns as $column) {
                $this->addSql(sprintf('UPDATE %1$s SET %2$s = GREATEST(0.1, ROUND(CAST(%2$s AS DECIMAL(40, 6)), 1)) WHERE %2$s > 0', $table, $column));
            }
        }

        foreach (self::Settings as $setting) {
            $distance = (float)$this->connection->fetchOne(sprintf('SELECT JSON_VALUE(`data`, \'$.%s\') FROM setting WHERE `key` = \'order\'', $setting));

            if ($distance > 0) {
                $this->addSql(sprintf('UPDATE setting SET `data` = JSON_SET(`data`, \'$.%s\', %.1F) WHERE `key` = \'order\'', $setting, max(0.1, round($distance, 1))));
            }
        }
    }

    public function down(Schema $schema): void
    {
    }
}
