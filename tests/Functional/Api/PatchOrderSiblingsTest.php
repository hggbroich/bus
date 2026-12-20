<?php

namespace App\Tests\Functional\Api;

use App\Entity\Order;
use App\Entity\School;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Unique;

/**
 * The school sends the siblings of an order as a whole list. Entries that stay carry their id, entries missing are
 * removed. Each entry names either the student at the school or the school of the sibling.
 */
class PatchOrderSiblingsTest extends WriteApiTestCase {

    public function testSiblingsAreReplaced(): void {
        $id = $this->createOrder()->getId();
        $lena = $this->fetchSiblingRows($id)[0];
        $this->addOtherSchool();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [
            [ 'id' => $lena['id'], 'firstname' => 'Lena', 'lastname' => 'Mustermann', 'birthday' => '2014-07-09', 'studentAtSchoolExternalId' => '90002' ],
            [ 'firstname' => ' Paul ', 'lastname' => 'Mustermann', 'birthday' => '2017-01-02', 'schoolNumber' => 990004 ]
        ] ]);

        self::assertResponseStatusCodeSame(200);
        $rows = $this->fetchSiblingRows($id);
        $this->assertCount(2, $rows);
        $this->assertSame([ $lena['id'], '2014-07-09' ], [ $rows[0]['id'], $rows[0]['birthday'] ]);
        $this->assertSame([ 'Paul', '2017-01-02', null ], [ $rows[1]['firstname'], $rows[1]['birthday'], $rows[1]['student_at_school_id'] ]);
        $this->assertCount(2, $this->responseJson()['siblings']);
    }

    public function testSiblingMissingInListIsRemoved(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [ ] ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame([ ], $this->fetchSiblingRows($id));
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $before['ticket_id'], $before['fare_level_id'] ], [ $row['ticket_id'], $row['fare_level_id'] ], 'The school sets ticket and fare level itself.');
    }

    /**
     * The response lists the siblings as reading does, also after an entry before them was removed.
     */
    public function testResponseListsSiblingsAsRead(): void {
        $id = $this->createOrder()->getId();
        $this->addOtherSchool();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [
            [ 'firstname' => 'Paul', 'lastname' => 'Mustermann', 'birthday' => '2017-01-02', 'schoolNumber' => 990004 ]
        ] ]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->responseJson();
        $this->assertTrue(array_is_list($response['siblings']));
        $this->assertSameJson($this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0], $response);
    }

    public function testSiblingsNotSentStay(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchSiblingRows($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'firstname' => 'Erich' ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($before, $this->fetchSiblingRows($id));
    }

    /**
     * The portal does not pass a change on to the order of the sibling. That is up to the school.
     */
    public function testOrderOfSiblingStays(): void {
        $id = $this->createOrder()->getId();
        $other = $this->createOrder('90002', '90001')->getId();
        $before = $this->fetchSiblingRows($other);
        $otherRow = $this->fetchOrderRow($other);

        $this->patch($id, [ 'checksum' => $this->readChecksumOf($id), 'siblings' => [ ] ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($before, $this->fetchSiblingRows($other));
        $this->assertSame($otherRow, $this->fetchOrderRow($other));
    }

    public function testIdOfOtherOrderIsRejected(): void {
        $id = $this->createOrder()->getId();
        $other = $this->createOrder('90002', '90001')->getId();
        $foreign = $this->fetchSiblingRows($other)[0]['id'];
        $before = $this->fetchSiblingRows($id);

        $this->patch($id, [ 'checksum' => $this->readChecksumOf($id), 'siblings' => [
            [ 'id' => $foreign, 'firstname' => 'Erik', 'lastname' => 'Mustermann', 'birthday' => '2012-03-04', 'studentAtSchoolExternalId' => '90001' ]
        ] ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'siblings[0].id' ], $this->violatedFields());
        $this->assertSame([ Choice::NO_SUCH_CHOICE_ERROR ], array_column($this->responseJson()['violations'], 'code'));
        $this->assertSame($before, $this->fetchSiblingRows($id));
    }

    public function testStudentCannotBeOwnSibling(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [
            [ 'firstname' => 'Erik', 'lastname' => 'Mustermann', 'birthday' => '2012-03-04', 'studentAtSchoolExternalId' => '90001' ]
        ] ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'siblings[0].studentAtSchoolExternalId' ], $this->violatedFields());
        $this->assertSame([ Order::SIBLING_IS_STUDENT_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testSiblingListedTwiceIsRejected(): void {
        $id = $this->createOrder()->getId();
        $lena = [ 'firstname' => 'Lena', 'lastname' => 'Mustermann', 'birthday' => '2014-07-08', 'studentAtSchoolExternalId' => '90002' ];

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [ $lena, $lena ] ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'siblings[1].studentAtSchoolExternalId' ], $this->violatedFields());
        $this->assertSame([ Unique::IS_NOT_UNIQUE ], array_column($this->responseJson()['violations'], 'code'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function faultySiblings(): array {
        $lena = [ 'firstname' => 'Lena', 'lastname' => 'Mustermann', 'birthday' => '2014-07-08', 'studentAtSchoolExternalId' => '90002' ];

        return [
            'empty first name' => [ [ 'firstname' => '' ] + $lena, 'siblings[0].firstname' ],
            'no last name' => [ array_diff_key($lena, [ 'lastname' => true ]), 'siblings[0].lastname' ],
            'no birthday' => [ array_diff_key($lena, [ 'birthday' => true ]), 'siblings[0].birthday' ],
            'faulty birthday' => [ [ 'birthday' => '08.07.2014' ] + $lena, 'siblings[0].birthday' ],
            'unknown student' => [ [ 'studentAtSchoolExternalId' => '99999' ] + $lena, 'siblings[0].studentAtSchoolExternalId' ],
            'unknown school' => [ [ 'schoolNumber' => 123456, 'studentAtSchoolExternalId' => null ] + $lena, 'siblings[0].schoolNumber' ],
            'neither student nor school' => [ [ 'studentAtSchoolExternalId' => null ] + $lena, 'siblings[0].schoolNumber' ],
            'student and school' => [ [ 'schoolNumber' => 990002 ] + $lena, 'siblings[0].schoolNumber' ],
            'unknown id' => [ [ 'id' => 999999 ] + $lena, 'siblings[0].id' ]
        ];
    }

    /**
     * @param array<string, mixed> $sibling
     */
    #[DataProvider('faultySiblings')]
    public function testFaultySiblingIsRejected(array $sibling, string $path): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchSiblingRows($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [ $sibling ] ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $path ], $this->violatedFields());
        $this->assertNotContains(null, array_column($this->responseJson()['violations'], 'code'), 'Each violation has a code.');
        $this->assertSame($before, $this->fetchSiblingRows($id));
    }

    public function testUnknownFieldOfSiblingIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'siblings' => [
            [ 'firstname' => 'Lena', 'lastname' => 'Mustermann', 'birthday' => '2014-07-08', 'studentAtSchoolExternalId' => '90002', 'school' => 990001 ]
        ] ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'siblings[0].school' ], $this->violatedFields());
    }

    private function readChecksumOf(int $id): string {
        foreach($this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31') as $order) {
            if($order['id'] === $id) {
                return $order['checksum'];
            }
        }

        $this->fail('Order not found.');
    }

    private function addOtherSchool(): void {
        $this->em()->persist(new School()->setSchoolNumber(990004)->setName('Grundschule Würselen')->setAddress('Schulweg 4')->setPlz(52146)->setCity('Würselen'));
        $this->em()->flush();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSiblingRows(int $id): array {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM student_sibling WHERE order_id = ? ORDER BY id', [ $id ]);
    }
}
