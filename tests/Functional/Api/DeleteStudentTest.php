<?php

namespace App\Tests\Functional\Api;

use App\Entity\Student;
use PHPUnit\Framework\Attributes\DataProvider;

class DeleteStudentTest extends CreateApiTestCase {

    private const string Uri = '/api/students/by-external-id/90002';

    public function testStudentIsDeleted(): void {
        $this->delete(self::Uri, $this->readEtag());

        self::assertResponseStatusCodeSame(204);
        $this->assertFalse($this->exists());

        $this->delete(self::Uri, sprintf('"%s"', str_repeat('0', 64)));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function orders(): iterable {
        yield 'order of the student' => [ '90002', null ];
        yield 'order of a sibling' => [ '90001', '90002' ];
    }

    /**
     * The school needs orders for billing, also those of former school years.
     */
    #[DataProvider('orders')]
    public function testStudentInOrderStays(string $externalId, string|null $siblingExternalId): void {
        $this->createOrder($externalId, $siblingExternalId, schoolYear: 2024);

        $this->delete(self::Uri, $this->readEtag());

        self::assertResponseStatusCodeSame(409);
        $this->assertTrue($this->exists());
    }

    public function testChangedStudentStays(): void {
        $etag = $this->readEtag();
        $this->em()->getConnection()->executeStatement('UPDATE student SET grade = ? WHERE external_id = ?', [ '08A', '90002' ]);

        $this->delete(self::Uri, $etag);

        self::assertResponseStatusCodeSame(412);
        $this->assertTrue($this->exists());
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function faultyHeaders(): iterable {
        yield 'missing' => [ null, 428 ];
        yield 'star' => [ '*', 400 ];
        yield 'without quotes' => [ str_repeat('0', 64), 400 ];
        yield 'weak' => [ sprintf('W/"%s"', str_repeat('0', 64)), 400 ];
    }

    #[DataProvider('faultyHeaders')]
    public function testChecksumIsRequired(string|null $ifMatch, int $status): void {
        $this->delete(self::Uri, $ifMatch);

        self::assertResponseStatusCodeSame($status);
        $this->assertTrue($this->exists());
    }

    public function testTokenNeedsRightToDelete(): void {
        $this->delete(self::Uri, $this->readEtag(), self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(403);
        $this->assertTrue($this->exists());
    }

    private function readEtag(): string {
        return sprintf('"%s"', $this->requestApi(self::Uri)['checksum']);
    }

    private function exists(): bool {
        return $this->em()->getRepository(Student::class)->count([ 'externalId' => '90002' ]) === 1;
    }
}
