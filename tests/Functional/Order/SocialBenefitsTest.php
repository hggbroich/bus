<?php

namespace App\Tests\Functional\Order;

use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Social benefits belong to the student. Orders show them, but nobody changes them there.
 */
class SocialBenefitsTest extends FunctionalTestCase {

    use ClockSensitiveTrait;

    /**
     * @return iterable<string, array{string, int[]}>
     */
    public static function schoolYears(): iterable {
        yield 'last day of 2026/27' => [ '2027-07-31 12:00', [ 0, 1, 1 ] ];
        yield 'first day of 2027/28' => [ '2027-08-01 12:00', [ 0, 0, 1 ] ];
    }

    /**
     * Parents may prove the benefits after ordering. Orders of earlier school years keep what applied then.
     *
     * @param int[] $expected
     */
    #[DataProvider('schoolYears')]
    public function testOrdersFollowStudentFromCurrentSchoolYearOn(string $now, array $expected): void {
        $ids = array_map(fn(int $schoolYear): int => $this->createOrder('90001', null, schoolYear: $schoolYear)->getId(), [ 2025, 2026, 2027 ]);
        $sibling = $this->createOrder('90002', null)->getId();
        self::mockTime($now);

        $this->saveStudent([ 'Student[sgb12]' => true ]);

        $this->assertSame($expected, array_map(fn(int $id): int => $this->fetchOrderRow($id)['sgb12'], $ids));
        $this->assertSame('admin@example.com', $this->fetchOrderRow($ids[2])['updated_by']);
        $this->assertSame(1, $this->countRecordedChanges($ids[2]));
        $this->assertSame(0, $this->fetchOrderRow($sibling)['sgb12']);
    }

    public function testOrderFollowsStudentWhenBenefitsEnd(): void {
        $this->findStudent('90001')->setSgb12(true);
        $this->em()->flush();
        $id = $this->createOrder('90001', null)->setSgb12(true)->getId();
        $this->em()->flush();
        self::mockTime('2026-12-22 12:00');

        $this->saveStudent([ 'Student[sgb12]' => false ]);

        $this->assertSame(0, $this->fetchOrderRow($id)['sgb12']);
    }

    /**
     * An order may differ from its student, so only a change of the benefits themselves touches it.
     */
    public function testOtherChangesOfStudentKeepOrder(): void {
        $id = $this->createOrder('90001', null)->setSgb12(true)->getId();
        $this->em()->flush();
        $before = $this->fetchOrderRow($id);
        self::mockTime('2026-12-22 12:00');

        $this->saveStudent([ 'Student[busCompanyCustomerId]' => 'K-4711' ]);

        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function correctedSchoolYears(): iterable {
        yield 'current school year' => [ 2026, 1 ];
        yield 'earlier school year' => [ 2024, 0 ];
    }

    /**
     * An order which gets into the current school year by a correction follows the student like any other order of it.
     */
    #[DataProvider('correctedSchoolYears')]
    public function testOrderFollowsStudentWhenSchoolYearIsCorrected(int $schoolYear, int $expected): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->findStudent('90001')->setSgb12(true);
        $this->em()->flush();
        self::mockTime('2026-12-22 12:00');
        $this->login('admin@example.com');

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[schoolYear]' => (string)$schoolYear ]));

        self::assertResponseRedirects();
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $schoolYear, $expected ], [ $row['school_year'], $row['sgb12'] ]);
    }

    public function testBenefitsCannotBeChangedInOrder(): void {
        $id = $this->createOrder('90001', null)->setSgb12(true)->getId();
        $this->em()->flush();
        $this->login('admin@example.com');

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        self::assertSelectorExists('input[name="Order[sgb12]"][disabled]');
        $this->client->submit($crawler->filter('form[name="Order"]')->form());

        self::assertResponseRedirects();
        $this->assertSame(1, $this->fetchOrderRow($id)['sgb12']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function saveStudent(array $values): void {
        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="Student"]')->form($values));
        self::assertResponseRedirects();
        $this->em()->clear();
    }

    private function countRecordedChanges(int $id): int {
        return (int)$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM order_audit WHERE object_id = ? AND type = \'update\' AND diffs LIKE \'%sgb12%\'', [ $id ]);
    }
}
