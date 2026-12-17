<?php

namespace App\Tests\Functional\Api;

/**
 * Other applications read this response. Names, types and formats of all fields are part of the contract.
 */
class GetStudentsActionTest extends ApiTestCase {

    public function testRequestWithoutTokenIsRejected(): void {
        $this->client->request('GET', '/api/students');
        self::assertResponseStatusCodeSame(401);
    }

    public function testRequestWithInvalidTokenIsRejected(): void {
        $this->client->request('GET', '/api/students', server: [ 'HTTP_AUTHORIZATION' => 'Bearer invalid' ]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testResponse(): void {
        $response = $this->requestApi('/api/students');

        $this->assertSameJson([
            $this->expectedStudent($this->findStudent('90001')),
            $this->expectedStudent($this->findStudent('90002'))
        ], $response);
    }
}
