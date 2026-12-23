<?php

namespace App\Tests\Functional\Api;

class GetFunctionsActionTest extends ApiTestCase {

    /**
     * The software of the school looks for these names, so they must not change.
     */
    public function testFunctionsAreNamed(): void {
        $this->assertSame([
            'readSchoolYear' => true,
            'readSingleRecords' => true,
            'readProducts' => true,
            'readOrderSettings' => true,
            'readOrderCheck' => true
        ], $this->requestApi('/api/functions'));
    }

    public function testFunctionsNeedToken(): void {
        $this->client->request('GET', '/api/functions');

        self::assertResponseStatusCodeSame(401);
    }
}
