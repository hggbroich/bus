<?php

namespace App\Tests\Functional\Order;

use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Version\Version;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;

class RoundDistancesMigrationTest extends FunctionalTestCase {

    /**
     * The migration has to round like the portal does.
     */
    #[TestWith([ 3.44, 3.4 ])]
    #[TestWith([ 3.45, 3.5 ])]
    #[TestWith([ 0.04, 0.1 ])]
    #[TestWith([ 0.0, 0.0 ])]
    public function testStoredDistancesAreRounded(float $distance, float $expected): void {
        $id = $this->createOrder()->getId();
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE student SET distance_to_school = :d, confirmed_distance_to_school = :d, distance_to_public_school = :d, confirmed_distance_to_public_school = :d', [ 'd' => $distance ]);
        $connection->executeStatement('UPDATE `order` SET confirmed_distance_to_school = :d, confirmed_distance_to_public_school = :d', [ 'd' => $distance ]);

        $this->migrate();

        $student = $connection->fetchNumeric('SELECT distance_to_school, confirmed_distance_to_school, distance_to_public_school, confirmed_distance_to_public_school FROM student WHERE external_id = \'90001\'');
        $order = $connection->fetchNumeric('SELECT confirmed_distance_to_school, confirmed_distance_to_public_school FROM `order` WHERE id = ?', [ $id ]);
        $this->assertSame(array_fill(0, 6, $expected), [ ...$student, ...$order ]);
    }

    /**
     * Otherwise, a student just as far away as the minimum distance could not order any more.
     */
    public function testMinimumDistancesAreRounded(): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(OrderSettings::class);
        $settings->minimumDistanceSekI = 3.42;
        $settings->minimumDistanceSekII = null;
        $settingsManager->save();

        $this->migrate();

        self::ensureKernelShutdown();
        $settings = self::getContainer()->get(SettingsManagerInterface::class)->get(OrderSettings::class);
        $this->assertSame([ 3.4, null ], [ $settings->minimumDistanceSekI, $settings->minimumDistanceSekII ]);
    }

    private function migrate(): void {
        $migration = self::getContainer()->get('doctrine.migrations.dependency_factory')
            ->getMigrationRepository()
            ->getMigration(new Version('DoctrineMigrations\\Version20261223130000'))
            ->getMigration();
        $migration->up(new Schema());
        foreach($migration->getSql() as $query) {
            $this->em()->getConnection()->executeStatement($query->getStatement());
        }
    }
}
