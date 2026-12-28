<?php

namespace App\Tests\Functional\Api;

/**
 * Whoever needs a single record reads only that one. It must look the same as in the list.
 */
class GetSingleRecordTest extends ApiTestCase {

    public function testOrderIsTheSameAsInList(): void {
        $id = $this->createOrder()->getId();
        $this->createOrder('90002', '90001');

        $order = $this->requestApi(sprintf('/api/orders/%d', $id));

        $this->assertSame($id, $order['id']);
        $this->assertSame(array_column($this->requestApi('/api/orders?schoolYear=2026'), null, 'id')[$id], $order);
    }

    public function testStudentIsTheSameAsInList(): void {
        $student = $this->requestApi('/api/students/by-external-id/90002');

        $this->assertSame('Lena', $student['firstname']);
        $this->assertSame(array_column($this->requestApi('/api/students'), null, 'externalId')['90002'], $student);
    }

    public function testUnknownRecordsAreNotFound(): void {
        foreach([ '/api/orders/999999', '/api/orders/999999/check', '/api/students/by-external-id/99999' ] as $uri) {
            $this->client->request('GET', $uri, server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::API_TOKEN) ]);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testRecordsNeedToken(): void {
        $id = $this->createOrder()->getId();

        foreach([ sprintf('/api/orders/%d', $id), sprintf('/api/orders/%d/check', $id), '/api/students/by-external-id/90001', '/api/order-settings' ] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseStatusCodeSame(401);
        }
    }
}
