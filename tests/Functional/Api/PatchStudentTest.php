<?php

namespace App\Tests\Functional\Api;

use App\Api\OrderChanger;
use App\Api\ReferenceResolver;
use App\Entity\School;
use App\Entity\Stop;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Validator\Constraints\Collection;

/**
 * The school changes a student it finds by the ID of its own system. Only fields sent change, and they are checked as
 * in the admin area. Distances the school sends count as checked by the school, so the portal resets no confirmed
 * distance for them.
 */
class PatchStudentTest extends WriteApiTestCase {

    use ClockSensitiveTrait;

    public function testStudentIsChanged(): void {
        $stop = new Stop()->setExternalId('S2')->setName('Alsdorf Markt')->setLatitude(50.87)->setLongitude(6.17);
        $this->em()->persist($stop);
        $this->em()->flush();

        $this->patchStudent('90001', [
            'checksum' => $this->readStudentChecksum('90001'),
            'status' => 'Externe',
            'firstname' => ' Erich ',
            'lastname' => 'Musterfrau',
            'email' => 'erich@example.com',
            'grade' => '08B',
            'birthday' => '2012-03-05',
            'gender' => 'd',
            'street' => 'Bachweg',
            'houseNumber' => '7',
            'plz' => 52477,
            'city' => 'Alsdorf',
            'entranceDate' => '2021-08-01',
            'leaveDate' => '2027-07-31',
            'busCompanyCustomerId' => 'K-4711',
            'sgb12' => true,
            'stopExternalId' => 'S2',
            'publicSchoolNumber' => null,
            'paymentIntervalId' => null
        ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchStudentRow('90001');
        $this->assertSame(
            [ 'Externe', 'Erich', 'Musterfrau', 'erich@example.com', '08B', '2012-03-05', 'd', 'Bachweg', '7', 52477, 'Alsdorf', '2021-08-01', '2027-07-31', 'K-4711', 1, $stop->getId(), null, null ],
            [ $row['status'], $row['firstname'], $row['lastname'], $row['email'], $row['grade'], $row['birthday'], $row['gender'], $row['street'],
              $row['house_number'], $row['plz'], $row['city'], substr($row['entrance_date'], 0, 10), substr($row['leave_date'], 0, 10),
              $row['bus_company_customer_id'], $row['sgb12'], $row['stop_id'], $row['public_school_id'], $row['payment_interval_id'] ]
        );
    }

    public function testResponseIsStudentAsRead(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'grade' => '08B' ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $response = $this->responseJson();
        $this->assertSameJson($this->readStudent('90001'), $response);
    }

    /**
     * Parents may prove social benefits after ordering. The order follows, so its checksum changes as well.
     */
    public function testOrderFollowsSocialBenefits(): void {
        self::mockTime('2026-12-22 12:00');
        $id = $this->createOrder()->getId();
        $checksum = $this->readChecksum();

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'sgb12' => true ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame(1, $this->fetchOrderRow($id)['sgb12']);
        $this->assertNotSame($checksum, $this->readChecksum());
    }

    /**
     * The school sends a new customer ID only once, for the student.
     */
    public function testOrderGetsMissingCustomerId(): void {
        self::mockTime('2026-12-22 12:00');
        $id = $this->createOrder('90001', null)->getId();

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'busCompanyCustomerId' => 'K-4711' ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame('K-4711', $this->fetchOrderRow($id)['bus_company_customer_id']);
    }

    public function testFieldsNotSentStay(): void {
        $before = $this->fetchStudentRow('90001');

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'grade' => '08B' ]);

        self::assertResponseStatusCodeSame(200);
        $after = $this->fetchStudentRow('90001');
        $this->assertSame('08B', $after['grade']);
        $changed = [ 'grade' => true, 'updated_at' => true, 'updated_by' => true ];
        $this->assertSame(array_diff_key($before, $changed), array_diff_key($after, $changed));
    }

    /**
     * The school checks what it enters, so a distance of the parents it corrects stays confirmed.
     */
    public function testDistanceOfParentsChangedBySchoolKeepsConfirmedDistance(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'distanceToSchool' => 3.4, 'distanceToPublicSchool' => 4.5 ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ 3.4, 5.1, 4.5, 6.2 ], [ $row['distance_to_school'], $row['confirmed_distance_to_school'], $row['distance_to_public_school'], $row['confirmed_distance_to_public_school'] ]);
    }

    public function testSchoolConfirmsDistance(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'confirmedDistanceToSchool' => 7.25, 'confirmedDistanceToPublicSchool' => 0 ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ 5.1, 7.3, 6.2, 0.0 ], [ $row['distance_to_school'], $row['confirmed_distance_to_school'], $row['distance_to_public_school'], $row['confirmed_distance_to_public_school'] ]);
    }

    /**
     * An order keeps the data it was placed with. The school passes a change on to the order itself.
     */
    public function testOrderOfStudentStays(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'firstname' => 'Erich', 'city' => 'Alsdorf', 'confirmedDistanceToSchool' => 0 ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    public function testLeaveDateCanBeCleared(): void {
        $this->em()->getConnection()->executeStatement('UPDATE student SET leave_date = ? WHERE external_id = ?', [ '2027-07-31', '90001' ]);
        $this->em()->clear();

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'leaveDate' => null, 'grade' => null, 'busCompanyCustomerId' => '' ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ null, null, null ], [ $row['leave_date'], $row['grade'], $row['bus_company_customer_id'] ]);
    }

    public function testCityWithoutFareLevelIsRejected(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'city' => 'Aachen' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'city' ], $this->violatedFields());
        $this->assertSame([ OrderChanger::CITY_WITHOUT_FARE_LEVEL_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testUnchangedCityWithoutFareLevelIsAccepted(): void {
        $this->findStudent('90001')->setCity('Aachen');
        $this->em()->flush();

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'city' => 'Aachen', 'firstname' => 'Erich' ]);

        self::assertResponseStatusCodeSame(200);
    }

    /**
     * The import stores a missing house number as empty, so the school may send back what it read.
     */
    public function testEmptyHouseNumberIsKept(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'houseNumber' => '' ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame('', $this->fetchStudentRow('90001')['house_number']);
    }

    public function testInfiniteDistanceIsRejected(): void {
        $this->patchStudent('90001', sprintf('{"checksum": "%s", "distanceToSchool": 1e999}', $this->readStudentChecksum('90001')));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'distanceToSchool' ], $this->violatedFields());
    }

    public function testPublicSchoolIsSetBySchoolNumber(): void {
        $school = $this->assignPrimarySchoolAsPublicSchool('90002');

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'publicSchoolNumber' => 990003 ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($school->getId(), $this->fetchStudentRow('90001')['public_school_id']);
    }

    /**
     * A confirmed distance belongs to its public school, so it stays only if the school sends one along with the school.
     */
    public function testConfirmedDistanceIsResetIfOnlyPublicSchoolChanges(): void {
        $this->assignPrimarySchoolAsPublicSchool('90002');

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'publicSchoolNumber' => 990003 ]);
        self::assertResponseStatusCodeSame(200);
        $this->assertSame(0.0, $this->fetchStudentRow('90001')['confirmed_distance_to_public_school']);
    }

    /**
     * A distance sent along with the school counts as confirmed, even if it equals the one stored.
     */
    public function testConfirmedDistanceSentWithPublicSchoolStays(): void {
        $this->assignPrimarySchoolAsPublicSchool('90002');
        $stored = $this->fetchStudentRow('90001')['confirmed_distance_to_public_school'];

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'publicSchoolNumber' => 990003, 'confirmedDistanceToPublicSchool' => $stored ]);
        self::assertResponseStatusCodeSame(200);
        $this->assertSame($stored, $this->fetchStudentRow('90001')['confirmed_distance_to_public_school']);
    }

    public function testSchoolNumberOfTwoSchoolsIsRejected(): void {
        $this->em()->persist(new School()->setSchoolNumber(990002)->setName('Zweite Schule')->setAddress('Weg 1')->setPlz(52477)->setCity('Alsdorf'));
        $this->em()->flush();

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'publicSchoolNumber' => 990002 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ ReferenceResolver::AMBIGUOUS_SCHOOL_NUMBER_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    /**
     * New students often have no address yet, so several of them have none at the same time.
     */
    public function testEmailCanBeCleared(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'email' => null ]);
        self::assertResponseStatusCodeSame(200);

        $this->patchStudent('90002', [ 'checksum' => $this->readStudentChecksum('90002'), 'email' => '' ]);
        self::assertResponseStatusCodeSame(200);

        $this->assertNull($this->fetchStudentRow('90001')['email']);
        $this->assertNull($this->fetchStudentRow('90002')['email']);
    }

    public function testEmailOfOtherStudentIsRejected(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'email' => 'Lena@Example.com' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'email' ], $this->violatedFields());
        $this->assertSame([ UniqueEntity::NOT_UNIQUE_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function faultyValues(): array {
        return [
            'empty status' => [ 'status', ' ' ],
            'misspelled status' => [ 'status', 'Aktiv' ],
            'empty first name' => [ 'firstname', '' ],
            'too long last name' => [ 'lastname', str_repeat('a', 256) ],
            'invalid email' => [ 'email', 'erik' ],
            'too long grade' => [ 'grade', str_repeat('a', 256) ],
            'date not as sent' => [ 'birthday', '2012-02-30' ],
            'date with time' => [ 'entranceDate', '2022-08-01T00:00:00+02:00' ],
            'unknown gender' => [ 'gender', 'w' ],
            'street as null' => [ 'street', null ],
            'negative postal code' => [ 'plz', -1 ],
            'negative distance' => [ 'distanceToSchool', -0.5 ],
            'negative confirmed distance' => [ 'confirmedDistanceToPublicSchool', -1 ],
            'unknown stop' => [ 'stopExternalId', 'S9' ],
            'unknown public school' => [ 'publicSchoolNumber', 123456 ],
            'unknown payment interval' => [ 'paymentIntervalId', 999999 ]
        ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(string $field, mixed $value): void {
        $before = $this->fetchStudentRow('90001');

        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), $field => $value ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], array_values(array_unique($this->violatedFields())));
        $this->assertNotContains(null, array_column($this->responseJson()['violations'], 'code'), 'Each violation has a code.');
        $this->assertSame($before, $this->fetchStudentRow('90001'));
    }

    /**
     * The school finds the student by its own ID, so the ID cannot change through the API.
     */
    public function testExternalIdIsNotWritable(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001'), 'externalId' => '90009' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'externalId' ], $this->violatedFields());
        $this->assertSame([ Collection::NO_SUCH_FIELD_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testTokenWithoutRightToWriteIsRejected(): void {
        $this->patchStudent('90001', [ 'checksum' => $this->readStudentChecksum('90001') ], token: self::API_TOKEN);

        self::assertResponseStatusCodeSame(403);
    }

    public function testOutdatedChecksumIsRejected(): void {
        $checksum = $this->readStudentChecksum('90001');
        $this->em()->getConnection()->executeStatement('UPDATE student SET grade = ? WHERE external_id = ?', [ '08B', '90001' ]);

        $this->patchStudent('90001', [ 'checksum' => $checksum, 'firstname' => 'Erich' ]);

        self::assertResponseStatusCodeSame(412);
        $this->assertSame('Der Schüler wurde inzwischen geändert. Bitte neu abrufen.', $this->responseJson()['detail']);
        $this->assertSame('Erik', $this->fetchStudentRow('90001')['firstname']);
    }

    public function testMissingChecksumIsRejected(): void {
        $this->patchStudent('90001', [ 'firstname' => 'Erich' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'checksum' ], $this->violatedFields());
    }

    public function testUnknownStudentIsNotFound(): void {
        $this->patchStudent('99999', [ 'checksum' => $this->readStudentChecksum('90001') ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testLockedStudentAsksToTryAgain(): void {
        $checksum = $this->readStudentChecksum('90001');

        $this->client->disableReboot();
        $this->em()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM student WHERE external_id = ? FOR UPDATE', [ '90001' ]);

        try {
            $this->patchStudent('90001', [ 'checksum' => $checksum ]);
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Retry-After', '5');
    }

    private function patchStudent(string $externalId, array|string $body, string|null $token = self::WRITE_TOKEN): void {
        $this->patchUri(sprintf('/api/students/by-external-id/%s', rawurlencode($externalId)), $body, $token);
    }

    private function readStudent(string $externalId): array {
        foreach($this->requestApi('/api/students') as $student) {
            if($student['externalId'] === $externalId) {
                return $student;
            }
        }

        $this->fail('Student not found.');
    }

    private function readStudentChecksum(string $externalId): string {
        return $this->readStudent($externalId)['checksum'];
    }

    private function fetchStudentRow(string $externalId): array {
        $this->em()->clear();

        return $this->em()->getConnection()->fetchAssociative('SELECT * FROM student WHERE external_id = ?', [ $externalId ]);
    }
}
