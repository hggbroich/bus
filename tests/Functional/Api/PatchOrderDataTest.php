<?php

namespace App\Tests\Functional\Api;

use App\Api\OrderChanger;
use App\Api\ReferenceResolver;
use App\Entity\FareLevel;
use App\Entity\PaymentInterval;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Ticket;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;

/**
 * The school changes the data of the child, ticket and fare level of an order. References are sent by the key the
 * school knows. The school sets ticket and fare level itself, so the portal checks them but does not assign them anew.
 */
class PatchOrderDataTest extends WriteApiTestCase {

    public function testDataOfChildIsChanged(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [
            'checksum' => $this->readChecksum(),
            'firstname' => ' Erich ',
            'lastname' => 'Musterfrau',
            'birthday' => '2012-03-05',
            'gender' => 'd',
            'street' => 'Bachweg',
            'houseNumber' => '7',
            'plz' => 52477,
            'city' => 'Alsdorf',
            'busCompanyCustomerId' => ' K-4711 ',
            'confirmedDistanceToSchool' => 7,
            'confirmedDistanceToPublicSchool' => 1.25
        ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame(
            [ 'Erich', 'Musterfrau', '2012-03-05', 'd', 'Bachweg', '7', 52477, 'Alsdorf', 'K-4711', 7.0, 1.3 ],
            [ $row['firstname'], $row['lastname'], $row['birthday'], $row['gender'], $row['street'], $row['house_number'], $row['plz'],
              $row['city'], $row['bus_company_customer_id'], $row['confirmed_distance_to_school'],
              $row['confirmed_distance_to_public_school'] ]
        );
    }

    public function testOrderIsExcludedFromContinuation(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->readChecksum();

        $this->patch($id, [ 'checksum' => $checksum, 'excludedFromContinuation' => true ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertTrue($this->responseJson()['excludedFromContinuation']);
        $this->assertSame(1, $this->fetchOrderRow($id)['excluded_from_continuation']);
        $this->assertNotSame($checksum, $this->readChecksum());
    }

    /**
     * Social benefits belong to the student, whom the order follows.
     */
    public function testSocialBenefitsAreRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'sgb12' => true ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'sgb12' ], $this->violatedFields());
        $this->assertSame(0, $this->fetchOrderRow($id)['sgb12']);
    }

    /**
     * The import stores a missing house number as empty, so the school may send back what it read.
     */
    public function testEmptyHouseNumberIsKept(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'houseNumber' => ' ' ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame('', $this->fetchOrderRow($id)['house_number']);
    }

    /**
     * The portal looks up the fare level by the city when the school office changes the order later, so a new city needs
     * a fare level.
     */
    public function testCityWithoutFareLevelIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'city' => 'Aachen' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'city' ], $this->violatedFields());
        $this->assertSame([ OrderChanger::CITY_WITHOUT_FARE_LEVEL_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testUnchangedCityWithoutFareLevelIsAccepted(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET city = \'Aachen\' WHERE id = ?', [ $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'city' => 'Aachen', 'firstname' => 'Erich' ]);

        self::assertResponseStatusCodeSame(200);
    }

    public function testPostalCodeCanBeCleared(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'plz' => null ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertNull($this->fetchOrderRow($id)['plz']);
    }

    public function testInfiniteDistanceIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, sprintf('{"checksum": "%s", "confirmedDistanceToSchool": 1e999}', $this->readChecksum()));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'confirmedDistanceToSchool' ], $this->violatedFields());
    }

    public function testReferencesAreChanged(): void {
        $id = $this->createOrder()->getId();
        $stop = new Stop()->setExternalId('S2')->setName('Alsdorf Markt')->setLatitude(50.87)->setLongitude(6.17);
        $this->em()->persist($stop);
        $this->em()->flush();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'stopExternalId' => 'S2', 'publicSchoolNumber' => null, 'paymentIntervalId' => null ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $stop->getId(), null, null ], [ $row['stop_id'], $row['public_school_id'], $row['payment_interval_id'] ]);
    }

    /**
     * A confirmed distance belongs to its public school, so it stays only if the school sends one along with the school.
     */
    public function testConfirmedDistanceIsResetIfOnlyPublicSchoolChanges(): void {
        $id = $this->createOrder()->getId();
        $this->assignPrimarySchoolAsPublicSchool('90002');

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'publicSchoolNumber' => 990003 ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame(0.0, $this->fetchOrderRow($id)['confirmed_distance_to_public_school']);
    }

    public function testPublicSchoolIsFoundBySchoolNumber(): void {
        $id = $this->createOrder()->getId();
        $school = $this->assignPrimarySchoolAsPublicSchool('90002');

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'publicSchoolNumber' => 990003 ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($school->getId(), $this->fetchOrderRow($id)['public_school_id']);
    }

    /**
     * The school number is not unique in the portal, so the portal cannot choose between two schools.
     */
    public function testSchoolNumberOfTwoSchoolsIsRejected(): void {
        $id = $this->createOrder()->getId();
        $this->em()->persist(new School()->setSchoolNumber(990002)->setName('Zweite Schule')->setAddress('Weg 1')->setPlz(52477)->setCity('Alsdorf'));
        $this->em()->flush();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'publicSchoolNumber' => 990002 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'publicSchoolNumber' ], $this->violatedFields());
        $this->assertSame([ ReferenceResolver::AMBIGUOUS_SCHOOL_NUMBER_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testTicketAndFareLevelAreSetBySchool(): void {
        $id = $this->createOrder()->getId();
        $ticket = $this->em()->getRepository(Ticket::class)->findOneBy([ 'name' => '2. Kind' ]);
        $fareLevel = $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Alsdorf' ]);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'ticketId' => $ticket->getId(), 'fareLevelId' => $fareLevel->getId() ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $ticket->getId(), $fareLevel->getId() ], [ $row['ticket_id'], $row['fare_level_id'] ]);
    }

    /**
     * The export takes the product of the ticket for the payment interval of the order, so the ticket must offer it.
     */
    public function testPaymentIntervalMustFitTicket(): void {
        $id = $this->createOrder()->getId();
        $yearly = $this->addPaymentInterval('jährlich');

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'paymentIntervalId' => $yearly->getId() ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'paymentIntervalId' ], $this->violatedFields());
        $this->assertSame([ OrderChanger::TICKET_DOES_NOT_FIT_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testTicketMustFitPaymentInterval(): void {
        $id = $this->createOrder()->getId();
        $yearly = $this->addPaymentInterval('jährlich');
        $ticket = $this->em()->getRepository(Ticket::class)->findOneBy([ 'name' => '2. Kind' ]);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'paymentIntervalId' => $yearly->getId(), 'ticketId' => $ticket->getId() ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'ticketId' ], $this->violatedFields());
    }

    /**
     * A ticket without payment intervals has the same product for each.
     */
    public function testTicketWithoutPaymentIntervalsFitsEach(): void {
        $id = $this->createOrder()->getId();
        $yearly = $this->addPaymentInterval('jährlich');
        $ticket = new Ticket()->setName('Einzelticket')->setDescription('Ticket ohne Zahlweisen')->setPriority(5)->setDefaultExternalId('T5');
        $this->em()->persist($ticket);
        $this->em()->flush();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'paymentIntervalId' => $yearly->getId(), 'ticketId' => $ticket->getId() ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($ticket->getId(), $this->fetchOrderRow($id)['ticket_id']);
    }

    public function testCustomerIdCanBeCleared(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET bus_company_customer_id = ? WHERE id = ?', [ 'K-4711', $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'busCompanyCustomerId' => null ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertNull($this->fetchOrderRow($id)['bus_company_customer_id']);
    }

    public function testEmptyCustomerIdIsCleared(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET bus_company_customer_id = ? WHERE id = ?', [ 'K-4711', $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'busCompanyCustomerId' => ' ' ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertNull($this->fetchOrderRow($id)['bus_company_customer_id']);
    }

    public function testChangesOfApiAssignNoTicketAndFareLevel(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'firstname' => 'Anton', 'birthday' => '2015-01-01' ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ 'Anton', $before['ticket_id'], $before['fare_level_id'] ], [ $row['firstname'], $row['ticket_id'], $row['fare_level_id'] ]);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function faultyValues(): array {
        return [
            'empty first name' => [ 'firstname', ' ' ],
            'too long last name' => [ 'lastname', str_repeat('a', 256) ],
            'date not as sent' => [ 'birthday', '2012-02-30' ],
            'date with time' => [ 'birthday', '2012-03-04T00:00:00+01:00' ],
            'unknown gender' => [ 'gender', 'w' ],
            'empty street' => [ 'street', '' ],
            'too long house number' => [ 'houseNumber', str_repeat('1', 256) ],
            'negative postal code' => [ 'plz', -1 ],
            'empty city' => [ 'city', '' ],
            'first name as null' => [ 'firstname', null ],
            'negative distance' => [ 'confirmedDistanceToSchool', -0.5 ],
            'too long customer ID' => [ 'busCompanyCustomerId', str_repeat('1', 256) ],
            'unknown stop' => [ 'stopExternalId', 'S9' ],
            'unknown public school' => [ 'publicSchoolNumber', 123456 ],
            'unknown payment interval' => [ 'paymentIntervalId', 999999 ],
            'unknown ticket' => [ 'ticketId', 999999 ],
            'unknown fare level' => [ 'fareLevelId', 999999 ],
            'ticket as null' => [ 'ticketId', null ]
        ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(string $field, mixed $value): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), $field => $value ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], array_values(array_unique($this->violatedFields())));
        $this->assertNotContains(null, array_column($this->responseJson()['violations'], 'code'), 'Each violation has a code.');
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    public function testCodesNameKindOfFault(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'birthday' => '04.03.2012', 'gender' => 'w', 'ticketId' => 999999 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            [ Date::INVALID_FORMAT_ERROR, Choice::NO_SUCH_CHOICE_ERROR, Choice::NO_SUCH_CHOICE_ERROR ],
            array_column($this->responseJson()['violations'], 'code')
        );
    }

    private function addPaymentInterval(string $name): PaymentInterval {
        $paymentInterval = new PaymentInterval();
        $paymentInterval->name = $name;
        $this->em()->persist($paymentInterval);
        $this->em()->flush();

        return $paymentInterval;
    }
}
