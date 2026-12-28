<?php

namespace App\Tests\Functional\Api;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The checksum changes with everything the school may change or decides on, but not with the portal's own checks.
 */
class ChecksumTest extends ApiTestCase {

    public static function changesOfOrder(): array {
        return [
            'data of the child' => [ 'UPDATE `order` SET firstname = \'Lea\' WHERE id = ?' ],
            'address of the child' => [ 'UPDATE `order` SET city = \'Alsdorf\' WHERE id = ?' ],
            'birthday of the child' => [ 'UPDATE `order` SET birthday = \'2012-03-05\' WHERE id = ?' ],
            'stop' => [ 'UPDATE `order` SET stop_id = NULL WHERE id = ?' ],
            'public school' => [ 'UPDATE `order` SET public_school_id = NULL WHERE id = ?' ],
            'distance' => [ 'UPDATE `order` SET confirmed_distance_to_school = 7.3 WHERE id = ?' ],
            'social benefits' => [ 'UPDATE `order` SET sgb12 = 1 WHERE id = ?' ],
            'school year' => [ 'UPDATE `order` SET school_year = 2027 WHERE id = ?' ],
            'account' => [ 'UPDATE `order` SET depositor_city = \'Alsdorf\' WHERE id = ?' ],
            'IBAN' => [ 'UPDATE `order` SET encrypted_iban = \'other\' WHERE id = ?' ],
            'ticket' => [ 'UPDATE `order` SET ticket_id = NULL WHERE id = ?' ],
            'fare level' => [ 'UPDATE `order` SET fare_level_id = (SELECT id FROM fare_level WHERE city = \'Alsdorf\' LIMIT 1) WHERE id = ?' ],
            'name of sibling' => [ 'UPDATE student_sibling SET firstname = \'Lea\' WHERE order_id = ?' ],
            'birthday of sibling' => [ 'UPDATE student_sibling SET birthday = \'2014-07-09\' WHERE order_id = ?' ],
            'sibling at our school' => [ 'UPDATE student_sibling SET student_at_school_id = NULL WHERE order_id = ?' ],
            'school of sibling' => [ 'UPDATE student_sibling SET school_id = (SELECT id FROM school LIMIT 1) WHERE order_id = ?' ]
        ];
    }

    #[DataProvider('changesOfOrder')]
    public function testChecksumOfOrderChanges(string $sql): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->orderChecksum();

        $this->execute($sql, [ $id ]);

        $this->assertNotSame($checksum, $this->orderChecksum());
    }

    public function testChecksumOfOrderChangesWithRemovedSibling(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->orderChecksum();

        $this->execute('DELETE FROM student_sibling WHERE order_id = ?', [ $id ]);

        $this->assertNotSame($checksum, $this->orderChecksum());
    }

    public function testChecksumOfOrderChangesWithOriginOfAccount(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->orderChecksum();

        $this->execute('UPDATE `order` SET account_changed_by = ? WHERE id = ?', [ 'eltern@example.com', $id ]);

        $this->assertNotSame($checksum, $this->orderChecksum());
    }

    public function testChecksumOfOrderStaysWhenOrderIsChecked(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->orderChecksum();

        $this->execute('UPDATE `order` SET is_incorrect = 1, last_checked_at = NOW(), updated_at = NOW() WHERE id = ?', [ $id ]);

        $this->assertSame($checksum, $this->orderChecksum());
    }

    public function testChecksumOfOrderStaysWhenStudentChanges(): void {
        $this->createOrder();
        $checksum = $this->orderChecksum();

        $this->execute('UPDATE student SET city = ?, confirmed_distance_to_school = 7.3 WHERE external_id = ?', [ 'Alsdorf', '90001' ]);

        $this->assertSame($checksum, $this->orderChecksum());
    }

    public function testChecksumOfStudentChangesWithDistance(): void {
        $checksum = $this->studentChecksum();

        $this->execute('UPDATE student SET confirmed_distance_to_school = 7.3 WHERE external_id = ?', [ '90001' ]);

        $this->assertNotSame($checksum, $this->studentChecksum());
    }

    public function testChecksumOfStudentStaysWhenOrderChanges(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->studentChecksum();

        $this->execute('UPDATE `order` SET city = ? WHERE id = ?', [ 'Alsdorf', $id ]);

        $this->assertSame($checksum, $this->studentChecksum());
    }

    public function testChecksumIsHexadecimal(): void {
        $this->createOrder();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->orderChecksum());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->studentChecksum());
    }

    private function orderChecksum(): string {
        $this->em()->clear();

        return $this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0]['checksum'];
    }

    private function studentChecksum(): string {
        $this->em()->clear();
        $students = array_column($this->requestApi('/api/students'), null, 'externalId');

        return $students['90001']['checksum'];
    }

    private function execute(string $sql, array $parameters): void {
        $this->em()->getConnection()->executeStatement($sql, $parameters);
    }
}
