<?php

namespace App\Tests\Functional\Api;

class PatchOrderSchoolYearTest extends CreateApiTestCase {

    /**
     * The school chooses ticket and fare level itself, so they stay unless sent along.
     */
    public function testSchoolYearIsCorrected(): void {
        $id = $this->createOrder(schoolYear: 2025)->getId();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'schoolYear' => 2026 ], self::CREATE_TOKEN);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame(2026, $this->responseJson()['schoolYear']);
        $after = $this->fetchOrderRow($id);
        $this->assertSame([ 2026, $before['ticket_id'], $before['fare_level_id'] ], [ $after['school_year'], $after['ticket_id'], $after['fare_level_id'] ]);
    }

    public function testSchoolYearWithOtherOrderIsRejected(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $id = $this->createOrder('90001', null)->getId();
        $checksum = $this->requestApi(sprintf('/api/orders/%d', $id))['checksum'];

        $this->patch($id, [ 'checksum' => $checksum, 'schoolYear' => 2025 ], self::CREATE_TOKEN);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'schoolYear' ], $this->violatedFields());
        $this->assertSame(2026, $this->fetchOrderRow($id)['school_year']);
    }

    /**
     * The ticket of the sibling depends on this order, as it does when an order is deleted.
     */
    public function testOrderListedBySiblingKeepsSchoolYear(): void {
        $id = $this->createOrder('90001', null)->getId();
        $siblingOrder = $this->createOrder('90002', '90001')->getId();
        $checksum = $this->requestApi(sprintf('/api/orders/%d', $id))['checksum'];

        $this->patch($id, [ 'checksum' => $checksum, 'schoolYear' => 2025, 'street' => 'Bachweg' ], self::CREATE_TOKEN);

        self::assertResponseStatusCodeSame(409);
        $this->assertSame([ $siblingOrder ], $this->responseJson()['orderIds']);
        $this->assertSame($checksum, $this->requestApi(sprintf('/api/orders/%d', $id))['checksum']);

        $siblingChecksum = $this->requestApi(sprintf('/api/orders/%d', $siblingOrder))['checksum'];
        $this->patch($siblingOrder, [ 'checksum' => $siblingChecksum, 'siblings' => [ ] ]);
        $this->patch($id, [ 'checksum' => $checksum, 'schoolYear' => 2025 ], self::CREATE_TOKEN);
        self::assertResponseStatusCodeSame(200);
    }

    public function testImpossibleSchoolYearIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'schoolYear' => 26 ], self::CREATE_TOKEN);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'schoolYear' ], $this->violatedFields());
    }

    /**
     * A token which corrects data may send the school year back as read, but not change it.
     */
    public function testChangeNeedsRightToCreateAndDelete(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'schoolYear' => 2026, 'street' => 'Bachweg' ]);
        self::assertResponseStatusCodeSame(200);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'schoolYear' => 2025 ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertSame(2026, $this->fetchOrderRow($id)['school_year']);
    }
}
