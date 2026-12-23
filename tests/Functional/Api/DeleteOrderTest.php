<?php

namespace App\Tests\Functional\Api;

use App\Entity\Order;
use PHPUnit\Framework\Attributes\DataProvider;

class DeleteOrderTest extends CreateApiTestCase {

    /**
     * Whoever deletes an order wants none from the continuation either, so the previous order is done.
     */
    public function testOrderIsDeleted(): void {
        $previous = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $id = $this->createOrder()->getId();

        $this->deleteOrder($id);

        self::assertResponseStatusCodeSame(204);
        $this->assertFalse($this->exists($id));
        $this->assertNotNull($this->fetchOrderRow($previous)['continued_at']);

        $this->delete(sprintf('/api/orders/%d', $id), sprintf('"%s"', str_repeat('0', 64)));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The ticket of the sibling depends on this order, and the school calculates it itself.
     */
    public function testOrderListedBySiblingStays(): void {
        $id = $this->createOrder('90001', null)->getId();
        $siblingOrder = $this->createOrder('90002', '90001')->getId();

        $this->deleteOrder($id);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame([ $siblingOrder ], $this->responseJson()['orderIds']);
        $this->assertTrue($this->exists($id));

        $checksum = $this->requestApi(sprintf('/api/orders/%d', $siblingOrder))['checksum'];
        $this->patch($siblingOrder, [ 'checksum' => $checksum, 'siblings' => [ ] ]);
        self::assertResponseStatusCodeSame(200);
        $this->deleteOrder($id);
        self::assertResponseStatusCodeSame(204);
    }

    public function testOrderListedInOtherSchoolYearIsDeleted(): void {
        $id = $this->createOrder('90001', null)->getId();
        $this->createOrder('90002', '90001', schoolYear: 2025);

        $this->deleteOrder($id);

        self::assertResponseStatusCodeSame(204);
    }

    public function testChangedOrderStays(): void {
        $id = $this->createOrder()->getId();
        $etag = $this->readEtag($id);
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET street = ? WHERE id = ?', [ 'Bachweg', $id ]);

        $this->delete(sprintf('/api/orders/%d', $id), $etag);

        self::assertResponseStatusCodeSame(412);
        $this->assertTrue($this->exists($id));
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function faultyHeaders(): iterable {
        yield 'missing' => [ null, 428 ];
        yield 'star' => [ '*', 400 ];
    }

    #[DataProvider('faultyHeaders')]
    public function testChecksumIsRequired(string|null $ifMatch, int $status): void {
        $id = $this->createOrder()->getId();

        $this->delete(sprintf('/api/orders/%d', $id), $ifMatch);

        self::assertResponseStatusCodeSame($status);
        $this->assertTrue($this->exists($id));
    }

    public function testTokenNeedsRightToDelete(): void {
        $id = $this->createOrder()->getId();

        $this->delete(sprintf('/api/orders/%d', $id), $this->readEtag($id), self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(403);
        $this->assertTrue($this->exists($id));
    }

    private function deleteOrder(int $id): void {
        $this->delete(sprintf('/api/orders/%d', $id), $this->readEtag($id));
    }

    private function readEtag(int $id): string {
        return sprintf('"%s"', $this->requestApi(sprintf('/api/orders/%d', $id))['checksum']);
    }

    private function exists(int $id): bool {
        return $this->em()->getRepository(Order::class)->count([ 'id' => $id ]) === 1;
    }
}
