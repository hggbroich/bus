<?php

namespace App\Tests\Functional\Admin;

use App\Entity\School;
use App\Settings\ExportSettings;
use App\Settings\KeyValuePair;
use App\Settings\ValueDataType;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Version\Version;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class ExportOrdersTest extends FunctionalTestCase {

    use ClockSensitiveTrait;

    private const string HEADER = 'Externe_Nr;Produkt1;Preisstufe;Vorname;Nachname;GebDat;Geschlecht;Strasse;Hausnummer;Tel_Priv;IBAN;Kto_Vorname;Kto_GebDat;Kto_Land;Mandant';

    public function testOrders(): void {
        $id = $this->createOrder()->getId();

        $mandator = new KeyValuePair();
        $mandator->key = 'Mandant';
        $mandator->value = '12';
        $mandator->type = ValueDataType::Integer;

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(ExportSettings::class);
        $settings->studentIdPrefix = 'WUE-';
        $settings->additionalColumns = [ $mandator ];
        $settingsManager->save();

        $template = tempnam(sys_get_temp_dir(), 'orders');
        file_put_contents($template, self::HEADER . "\n");

        $csv = $this->submitExportForm('/admin/order/export', [ 'export_request[csv]' => $template ]);
        unlink($template);

        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];
        $this->assertSame([
            self::HEADER . ';Order_ID',
            sprintf('WUE-90001;T0M;1;Erik;Mustermann;04.03.2012;M;Lindenweg;4;+4924051234567;%s;Erika;01.01.1980;DE;12;%d', $encryptedIban, $id)
        ], $csv);
    }

    public function testSiblings(): void {
        $id = $this->createOrder()->getId();

        $this->assertSame([
            'Bestellung_ID;Bestellung_Schueler_ID;GK_Schueler_ID;GK_Schulnummer;GK_Vorname;GK_Nachname;GK_GebDatum',
            sprintf('%d;90001;90002;;Lena;Mustermann;08.07.2014', $id)
        ], $this->submitExportForm('/admin/order/export/siblings'));
    }

    public function testDistrictGovernment(): void {
        $this->createOrder();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertCount(3, $csv);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * Only the order of the chosen school year counts, even if an order of another school year was placed at the same
     * time.
     */
    public function testDistrictGovernmentTakesOrderOfSchoolYear(): void {
        $this->createOrder(schoolYear: 2025);

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;;"Testgymnasium Alsdorf";990002', $csv[1]);

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2', 'export_request[schoolYear]' => '2025' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * The order keeps what the ticket was granted for in its school year, while the student may have moved since.
     */
    public function testDistrictGovernmentTakesDataOfOrder(): void {
        $this->createOrder();
        $this->findStudent('90001')
            ->setConfirmedDistanceToSchool(2.1)
            ->setConfirmedDistanceToPublicSchool(1.4)
            ->setStop(null)
            ->setPublicSchool(null);
        $this->em()->flush();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * Parents may prove social benefits after ordering, so the order follows the student. The order of an earlier school
     * year keeps what applied then.
     */
    #[TestWith([ 2026, 'true' ])]
    #[TestWith([ 2025, 'false' ])]
    public function testDistrictGovernmentTakesSocialBenefitsOfOrder(int $schoolYear, string $expected): void {
        self::mockTime('2026-12-22 12:00');
        $this->createOrder(schoolYear: $schoolYear);
        $this->findStudent('90001')->setSgb12(true);
        $this->em()->flush();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2', 'export_request[schoolYear]' => (string)$schoolYear ]);
        $this->assertSame(sprintf('90001;6.2;5.1;"Würselen Markt";%s;"1. Kind";"Testgymnasium Alsdorf";990002', $expected), $csv[1]);
    }

    /**
     * @return iterable<string, array{int|null, float, string}>
     */
    public static function checkedPublicSchools(): iterable {
        yield 'same school confirmed' => [ 990002, 6.2, '6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002' ];
        yield 'other school confirmed' => [ 990005, 3.5, '3.5;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Aachen";990005' ];
        yield 'other school not confirmed' => [ 990005, 0, '0;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002' ];
        yield 'no school' => [ null, 6.2, '0;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002' ];
    }

    /**
     * Parents may order before the school has checked the distances and which public school is the nearest. School and
     * distance only fit together.
     */
    #[DataProvider('checkedPublicSchools')]
    public function testDistrictGovernmentTakesRouteConfirmedAfterOrder(int|null $schoolNumber, float $distance, string $expected): void {
        $this->createOrder()
            ->setConfirmedDistanceToPublicSchool(0)
            ->setConfirmedDistanceToSchool(0);
        if($schoolNumber === 990005) {
            $this->em()->persist(new School()->setSchoolNumber(990005)->setName('Testgymnasium Aachen')->setAddress('Schulstraße 3')->setCity('Aachen')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(true));
            $this->em()->flush();
        }
        $this->findStudent('90001')->setPublicSchool($schoolNumber === null ? null : $this->em()->getRepository(School::class)->findOneBy([ 'schoolNumber' => $schoolNumber ]));
        $this->em()->flush();
        $this->findStudent('90001')->setConfirmedDistanceToPublicSchool($distance); // another public school resets the distance
        $this->em()->flush();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame('90001;' . $expected, $csv[1]);
    }

    /**
     * The school office may place an order before anybody completed the data of the student. What is empty in the order
     * documents nothing, and an incomplete address does not tell that the child has moved.
     */
    public function testDistrictGovernmentTakesRouteMissingInOrderFromStudent(): void {
        $this->createOrder()
            ->setHouseNumber('')
            ->setPlz(null)
            ->setStop(null)
            ->setPublicSchool(null)
            ->setConfirmedDistanceToPublicSchool(9.9)
            ->setConfirmedDistanceToSchool(0);
        $this->em()->flush();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * The route from a new address does not fit the order, so what the order lacks stays open after a move.
     */
    #[TestWith([ true, '90001;0;0;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002' ])]
    #[TestWith([ false, '90001;0;0;;false;"1. Kind";;' ])]
    public function testDistrictGovernmentTakesNoRouteOfNewAddress(bool $hasStopAndPublicSchool, string $expected): void {
        $order = $this->createOrder()
            ->setConfirmedDistanceToPublicSchool(0)
            ->setConfirmedDistanceToSchool(0);
        if(!$hasStopAndPublicSchool) {
            $order->setStop(null)->setPublicSchool(null);
        }
        $this->findStudent('90001')->setStreet('Ahornweg');
        $this->em()->flush();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame($expected, $csv[1]);
    }

    /**
     * Orders placed while their distances were integers get the decimals from the student, unless the route has changed.
     *
     * @param array{float, float} $distances to school and to the public school
     * @param array{float, float} $expected
     */
    #[TestWith([ [ 5.0, 6.0 ], 'Lindenweg', '4', true, [ 5.1, 6.2 ] ])]
    #[TestWith([ [ 5.0, 6.0 ], 'Lindenweg', '', true, [ 5.1, 6.2 ] ])]
    #[TestWith([ [ 4.0, 7.0 ], 'Lindenweg', '4', true, [ 4.0, 7.0 ] ])]
    #[TestWith([ [ 5.0, 6.0 ], 'Lindenweg', '4', false, [ 5.1, 6.0 ] ])]
    #[TestWith([ [ 5.0, 6.0 ], 'Lindenweg', '40', true, [ 5.0, 6.0 ] ])]
    #[TestWith([ [ 5.0, 6.0 ], 'Ahornweg', '4', true, [ 5.0, 6.0 ] ])]
    public function testMigrationAddsDecimalsToDistances(array $distances, string $street, string $houseNumber, bool $hasSamePublicSchool, array $expected): void {
        $order = $this->createOrder()
            ->setConfirmedDistanceToSchool($distances[0])
            ->setConfirmedDistanceToPublicSchool($distances[1])
            ->setStreet($street)
            ->setHouseNumber($houseNumber);
        if(!$hasSamePublicSchool) {
            $order->setPublicSchool(null);
        }
        $this->em()->flush();

        $migration = self::getContainer()->get('doctrine.migrations.dependency_factory')
            ->getMigrationRepository()
            ->getMigration(new Version('DoctrineMigrations\\Version20261219180000'))
            ->getMigration();
        $migration->up(new Schema());
        foreach($migration->getSql() as $query) {
            $this->em()->getConnection()->executeStatement($query->getStatement());
        }

        $row = $this->fetchOrderRow($order->getId());
        $this->assertEquals($expected, [ $row['confirmed_distance_to_school'], $row['confirmed_distance_to_public_school'] ]);
    }

    /**
     * @param array<string, string> $values
     * @return string[]
     */
    private function submitExportForm(string $uri, array $values = [ ]): array {
        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', $uri);

        $form = $crawler->filter('form[name="export_request"]')->form($values);
        if($form->has('export_request[startDate]')) {
            $form->setValues([
                'export_request[startDate]' => date('Y-m-d', strtotime('-1 day')),
                'export_request[endDate]' => date('Y-m-d', strtotime('+1 day'))
            ]);
        }
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');

        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        return explode("\n", trim(substr($csv, 3)));
    }
}
