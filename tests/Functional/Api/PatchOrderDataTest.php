<?php

namespace App\Tests\Functional\Api;

use App\Api\OrderChanger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;

/**
 * The school changes the data of the child of an order. The school sets ticket and fare level itself, so the portal
 * does not assign them anew when data they depend on changes through the API.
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
            'too long customer ID' => [ 'busCompanyCustomerId', str_repeat('1', 256) ]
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

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'birthday' => '04.03.2012', 'gender' => 'w' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ Date::INVALID_FORMAT_ERROR, Choice::NO_SUCH_CHOICE_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }
}
