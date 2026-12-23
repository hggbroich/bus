<?php

namespace App\Tests\Functional\Api;

use App\Entity\Student;
use PHPUnit\Framework\Attributes\DataProvider;

class CreateStudentTest extends CreateApiTestCase {

    private const array RequiredFields = [
        'externalId' => '90003',
        'status' => 'Aktive',
        'firstname' => 'Ida',
        'lastname' => 'Muster',
        'birthday' => '2016-02-01',
        'gender' => 'f',
        'street' => 'Lindenweg',
        'city' => 'Würselen',
        'entranceDate' => '2026-08-01'
    ];

    public function testStudentIsCreated(): void {
        $this->post('/api/students', [
            ...self::RequiredFields,
            'email' => 'ida@example.com', 'grade' => '05A', 'houseNumber' => '7', 'plz' => 52146, 'busCompanyCustomerId' => 'K-1',
            'sgb12' => true, 'stopExternalId' => 'S1', 'publicSchoolNumber' => 990002, 'confirmedDistanceToSchool' => 4.2, 'confirmedDistanceToPublicSchool' => 6.1
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $student = $this->responseJson();
        $this->assertSameJson($this->requestApi('/api/students/by-external-id/90003'), $student);
        $this->assertSame(
            [ '90003', 'Aktive', 'Ida', 'Muster', 'ida@example.com', '05A', 'f', 'Lindenweg', '7', 52146, 'Würselen', 'K-1', true, 'S1', 990002, 4.2, 6.1, 'api@example.com' ],
            [ $student['externalId'], $student['status'], $student['firstname'], $student['lastname'], $student['email'], $student['grade'], $student['gender'],
              $student['street'], $student['houseNumber'], $student['plz'], $student['city'], $student['busCompanyCustomerId'], $student['sgb12'], $student['stop']['externalId'],
              $student['publicSchool']['schoolNumber'], $student['confirmedDistanceToSchool'], $student['confirmedDistanceToPublicSchool'], $student['createdBy'] ]
        );
    }

    /**
     * New students often have neither an address at school nor measured distances yet.
     */
    public function testRequiredFieldsSuffice(): void {
        $this->post('/api/students', self::RequiredFields);
        self::assertResponseStatusCodeSame(201);
        $created = $this->responseJson();

        $this->post('/api/students', [ ...self::RequiredFields, 'externalId' => '90004' ]);
        self::assertResponseStatusCodeSame(201);

        $this->assertNull($created['email']);
        $this->assertSame('', $created['houseNumber']);
        $this->assertSameJson($this->requestApi('/api/students/by-external-id/90003'), $created);
    }

    public function testMissingFieldsAreNamedTogetherWithFaultyOnes(): void {
        $this->post('/api/students', [ 'externalId' => '90003', 'firstname' => 'Ida', 'grade' => str_repeat('a', 256) ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'status', 'lastname', 'birthday', 'gender', 'street', 'city', 'entranceDate', 'grade' ], $this->violatedFields());
        $this->assertNull($this->findStudentOrNull('90003'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function faultyValues(): iterable {
        yield 'no ID' => [ [ 'externalId' => ' ' ], 'externalId' ];
        yield 'invisible ID' => [ [ 'externalId' => "\u{00a0}\u{200b}" ], 'externalId' ];
        yield 'ID with slash' => [ [ 'externalId' => '9/3' ], 'externalId' ];
        yield 'misspelled status' => [ [ 'status' => 'Aktiv' ], 'status' ];
        yield 'city without fare level' => [ [ 'city' => 'Aachen' ], 'city' ];
        yield 'email of other student' => [ [ 'email' => 'lena@example.com' ], 'email' ];
        yield 'unknown field' => [ [ 'nickname' => 'Idi' ], 'nickname' ];
        yield 'checksum' => [ [ 'checksum' => 'abc' ], 'checksum' ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(array $values, string $field): void {
        $this->post('/api/students', [ ...self::RequiredFields, ...$values ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], $this->violatedFields());
        $this->assertCount(2, $this->em()->getRepository(Student::class)->findAll());
    }

    /**
     * The school may send a student twice, for example after a lost connection. The student stays as it is.
     */
    public function testExistingStudentIsNotChanged(): void {
        $this->post('/api/students', [ ...self::RequiredFields, 'externalId' => '90001' ]);

        self::assertResponseStatusCodeSame(409);
        $this->em()->clear();
        $this->assertSame('Erik', $this->findStudent('90001')->getFirstname());
    }

    public function testTokenNeedsRightToCreate(): void {
        $this->post('/api/students', self::RequiredFields, self::WRITE_TOKEN);
        self::assertResponseStatusCodeSame(403);

        $this->post('/api/students', self::RequiredFields, self::API_TOKEN);
        self::assertResponseStatusCodeSame(403);

        $this->post('/api/students', self::RequiredFields, null);
        self::assertResponseStatusCodeSame(401);

        $this->assertNull($this->findStudentOrNull('90003'));
    }

    /**
     * Taking the right to write from a token stops every change, whatever else the token may do.
     */
    public function testRightToCreateNeedsRightToWrite(): void {
        $this->em()->getConnection()->executeStatement('UPDATE api_access_token SET can_write = 0');
        $this->em()->clear();

        $this->post('/api/students', self::RequiredFields);

        self::assertResponseStatusCodeSame(403);
    }

    private function findStudentOrNull(string $externalId): Student|null {
        return $this->em()->getRepository(Student::class)->findOneBy([ 'externalId' => $externalId ]);
    }
}
