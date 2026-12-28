<?php

namespace App\Tests\Functional\Api;

use App\Settings\OrderSettings;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class StartContinuationTest extends CreateApiTestCase {

    public function testAllOrdersOfPreviousSchoolYearAreChecked(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $this->createOrder('90002', null, schoolYear: 2025);
        $this->createOrder('90001', null, schoolYear: 2024);

        $this->post('/api/continuations', [ 'schoolYear' => 2026, 'excludeGrades' => [ 'Q2' ] ]);

        self::assertResponseStatusCodeSame(202);
        $this->assertSame([ 'count' => 2 ], $this->responseJson());
        $this->assertSame(2, $this->countWaiting());
    }

    public function testSingleOrdersCanBeContinued(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->createOrder('90002', null, schoolYear: 2025);

        $this->post('/api/continuations', [ 'schoolYear' => 2026, 'excludeGrades' => [ ], 'orderIds' => [ $id ] ]);

        self::assertResponseStatusCodeSame(202);
        $this->assertSame([ 'count' => 1 ], $this->responseJson());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string[]}>
     */
    public static function faultyValues(): iterable {
        yield 'nothing' => [ [ ], [ 'schoolYear', 'excludeGrades' ] ];
        yield 'no grades' => [ [ 'schoolYear' => 2026 ], [ 'excludeGrades' ] ];
        yield 'empty grade' => [ [ 'schoolYear' => 2026, 'excludeGrades' => [ '' ] ], [ 'excludeGrades[0]' ] ];
        yield 'no order' => [ [ 'schoolYear' => 2026, 'excludeGrades' => [ ], 'orderIds' => [ ] ], [ 'orderIds' ] ];
        yield 'unknown order' => [ [ 'schoolYear' => 2026, 'excludeGrades' => [ ], 'orderIds' => [ 999999 ] ], [ 'orderIds[0]' ] ];
        yield 'unknown field' => [ [ 'schoolYear' => 2026, 'excludeGrades' => [ ], 'grades' => [ ] ], [ 'grades' ] ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(array $body, array $fields): void {
        $this->createOrder('90001', null, schoolYear: 2025);

        $this->post('/api/continuations', $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame($fields, $this->violatedFields());
        $this->assertSame(0, $this->countWaiting());
    }

    public function testOtherSchoolYearIsRefused(): void {
        $this->post('/api/continuations', [ 'schoolYear' => 2027, 'excludeGrades' => [ ] ]);

        self::assertResponseStatusCodeSame(409);
    }

    /**
     * The background task would skip every order without notice.
     */
    public function testClosedWindowIsRefused(): void {
        $settings = self::getContainer()->get(OrderSettings::class);
        $settings->windowEnd = new DateTime('yesterday');
        self::getContainer()->get(SettingsManagerInterface::class)->save($settings);

        $this->post('/api/continuations', [ 'schoolYear' => 2026, 'excludeGrades' => [ ] ]);

        self::assertResponseStatusCodeSame(409);
    }

    public function testTokenNeedsRightToCreate(): void {
        $this->post('/api/continuations', [ 'schoolYear' => 2026, 'excludeGrades' => [ ] ], self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(403);
    }

    private function countWaiting(): int {
        return $this->requestApi('/api/continuations/2026')['waiting'];
    }
}
