<?php

namespace App\Tests\Functional\Order;

use App\Entity\Gender;
use App\Entity\PaymentInterval;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Student;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An order keeps its data when the school corrects the student. The school office sees where both differ and decides.
 */
class StudentDifferenceTest extends FunctionalTestCase {

    use ClockSensitiveTrait;

    protected function setUp(): void {
        parent::setUp();
        self::mockTime('2026-12-22 12:00');
        $this->login('admin@example.com');
    }

    /**
     * @return iterable<string, array{callable(Student): mixed, string[]}>
     */
    public static function changes(): iterable {
        yield 'first name' => [ fn(Student $student) => $student->setFirstname('Eric'), [ 'Vorname', 'Erik', 'Eric' ] ];
        yield 'last name' => [ fn(Student $student) => $student->setLastname('Neumann'), [ 'Nachname', 'Mustermann', 'Neumann' ] ];
        yield 'birthday' => [ fn(Student $student) => $student->setBirthday(new DateTime('2012-04-03')), [ 'Geburtstag', '04.03.2012', '03.04.2012' ] ];
        yield 'gender' => [ fn(Student $student) => $student->setGender(Gender::Divers), [ 'Geschlecht', 'männlich', 'divers' ] ];
        yield 'street' => [ fn(Student $student) => $student->setStreet('Ahornweg'), [ 'Straße', 'Lindenweg', 'Ahornweg' ] ];
        yield 'house number' => [ fn(Student $student) => $student->setHouseNumber('5'), [ 'Hausnummer', '4', '5' ] ];
        yield 'postal code' => [ fn(Student $student) => $student->setPlz(52477), [ 'PLZ', '52146', '52477' ] ];
        yield 'city' => [ fn(Student $student) => $student->setCity('Alsdorf'), [ 'Ort', 'Würselen', 'Alsdorf' ] ];
        yield 'distance to school' => [ fn(Student $student) => $student->setConfirmedDistanceToSchool(3.25), [ 'Distanz zur Schule (geprüft)', '5,1 km', '3,25 km' ] ];
        yield 'distance to public school' => [ fn(Student $student) => $student->setConfirmedDistanceToPublicSchool(1.5), [ 'Distanz zur öffentlichen Schule (geprüft)', '6,2 km', '1,5 km' ] ];
    }

    #[DataProvider('changes')]
    public function testChangedStudentIsShown(callable $change, array $expected): void {
        $id = $this->createOrder('90001', null)->getId();
        $change($this->findStudent('90001'));
        $this->em()->flush();

        $this->assertDifferences([ $expected ], $id);
    }

    /**
     * The bus company may assign a new customer ID.
     */
    public function testChangedCustomerIdIsShown(): void {
        $id = $this->createOrder('90001', null)->setBusCompanyCustomerId('K-1')->getId();
        $this->findStudent('90001')->setBusCompanyCustomerId('K-4711');
        $this->em()->flush();

        $this->assertDifferences([ [ 'Kundennummer Busunternehmen', 'K-1', 'K-4711' ] ], $id);
    }

    public function testChangedReferencesAreShown(): void {
        $id = $this->createOrder('90001', null)->getId();
        $stop = new Stop()->setExternalId('S2')->setName('Alsdorf Markt')->setLatitude(50.82)->setLongitude(6.14);
        $school = new School()->setSchoolNumber(990005)->setName('Testgymnasium Aachen')->setAddress('Schulstraße 3')->setCity('Aachen')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(true);
        $paymentInterval = new PaymentInterval();
        $paymentInterval->name = 'jährlich';
        array_map($this->em()->persist(...), [ $stop, $school, $paymentInterval ]);
        $this->findStudent('90001')->setStop($stop)->setPublicSchool($school)->setPaymentInterval($paymentInterval);
        $this->em()->flush();

        // Another public school resets the confirmed distance of the student, which is no difference then.
        $this->assertDifferences([
            [ 'Zahlungsintervall', 'monatlich', 'jährlich' ],
            [ 'Haltestelle', 'Würselen Markt', 'Alsdorf Markt' ],
            [ 'Öffentliche Schule', 'Testgymnasium Alsdorf (990002)', 'Testgymnasium Aachen (990005)' ]
        ], $id);
    }

    /**
     * An order follows only a change of the student, so benefits recorded in the order alone show up as a difference.
     */
    public function testBenefitsOfOrderAreCompared(): void {
        $id = $this->createOrder('90001', null)->setSgb12(true)->getId();
        $this->em()->flush();

        $this->assertDifferences([ [ 'SGB12', 'Ja', 'Nein' ] ], $id);
    }

    public function testValuesMissingInOrderAreShown(): void {
        $id = $this->createOrder('90001', null)->setHouseNumber('')->setGender(Gender::Other)->getId();
        $this->em()->flush();

        $this->assertDifferences([ [ 'Geschlecht', 'fehlt', 'männlich' ], [ 'Hausnummer', 'fehlt', '4' ] ], $id);
    }

    /**
     * The ticket depends on the birthdays of the siblings, which the order keeps as well.
     */
    public function testChangedSiblingIsShown(): void {
        $id = $this->createOrder()->getId();
        $this->findStudent('90002')->setFirstname('Lea')->setLastname('Neumann')->setBirthday(new DateTime('2010-07-08'));
        $this->em()->flush();

        $this->assertDifferences([
            [ 'Vorname des Geschwisters Lea Neumann', 'Lena', 'Lea' ],
            [ 'Nachname des Geschwisters Lea Neumann', 'Mustermann', 'Neumann' ],
            [ 'Geburtstag des Geschwisters Lea Neumann', '08.07.2014', '08.07.2010' ]
        ], $id);
    }

    /**
     * @return iterable<string, array{int, callable(Student): mixed}>
     */
    public static function noDifferences(): iterable {
        yield 'nothing changed' => [ 2026, fn(Student $student) => $student ];
        yield 'earlier school year' => [ 2025, fn(Student $student) => $student->setLastname('Neumann') ];
        yield 'incomplete student' => [ 2026, fn(Student $student) => $student->setGender(Gender::Other)->setHouseNumber('')->setPlz(null)->setStop(null)->setPublicSchool(null)->setPaymentInterval(null)->setConfirmedDistanceToSchool(0)->setConfirmedDistanceToPublicSchool(0) ];
    }

    /**
     * Orders of earlier school years are done, and a value missing in the student does not question the one of the order.
     */
    #[DataProvider('noDifferences')]
    public function testNothingIsShown(int $schoolYear, callable $change): void {
        $id = $this->createOrder(schoolYear: $schoolYear)->getId();
        $change($this->findStudent('90001'));
        $this->em()->flush();

        $this->assertDifferences([ ], $id);
    }

    /**
     * A correction arrives with the import, so nobody opens the order for it. The list shows where to look.
     */
    public function testListContainsDifferingOrdersFromCurrentSchoolYearOn(): void {
        $ids = array_map(fn(int $schoolYear): int => $this->createOrder('90001', null, schoolYear: $schoolYear)->getId(), [ 2025, 2026, 2027 ]);
        $this->createOrder('90002', null);
        $this->findStudent('90001')->setLastname('Neumann')->setStreet('Ahornweg');
        $this->em()->flush();

        $this->client->click($this->client->request('GET', '/admin/order')->selectLink('Abweichungen vom Schüler anzeigen')->link());
        $crawler = $this->client->getCrawler();

        self::assertResponseIsSuccessful();
        $this->assertSame([
            [ 'Mustermann, Erik', '2026/27', 'Nachname, Straße' ],
            [ 'Mustermann, Erik', '2027/28', 'Nachname, Straße' ]
        ], $this->getRows($crawler->filter('.content-body table tbody tr, #main table tbody tr')));
        self::assertSelectorExists(sprintf('a[href*="/admin/order/%d/edit"]', $ids[1]));
    }

    /**
     * @param string[][] $expected
     */
    private function assertDifferences(array $expected, int $id): void {
        $this->em()->clear();
        $before = $this->fetchOrderRow($id);

        foreach([ '/admin/order/%d', '/admin/order/%d/edit' ] as $page) {
            $crawler = $this->client->request('GET', sprintf($page, $id));

            self::assertResponseIsSuccessful();
            $this->assertSame($expected, $this->getRows($crawler->filter('.alert-info table tbody tr')));
        }

        $after = $this->fetchOrderRow($id);
        unset($before['last_checked_at'], $after['last_checked_at']);
        $this->assertSame($before, $after);
    }

    /**
     * @return string[][]
     */
    private function getRows(Crawler $rows): array {
        return $rows->each(fn(Crawler $row): array => $row->filter('td')->each(fn(Crawler $cell): string => $cell->text()));
    }
}
