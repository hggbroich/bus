<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;

class GetFunctionsActionTest extends ApiTestCase {

    private const string WRITE_TOKEN = 'write-token-for-tests';

    private const array Requests = [
        'changeOrders' => [ 'PATCH', '/api/orders/0' ]
    ];

    protected function setUp(): void {
        parent::setUp();

        $this->em()->persist(
            new ApiAccessToken()
                ->setUser($this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]))
                ->setAccessToken(self::WRITE_TOKEN)
                ->setDescription('Token zum Schreiben')
                ->setCanWrite(true)
        );
        $this->em()->flush();
    }

    /**
     * The software of the school looks for these names, so they must not change.
     */
    public function testFunctionsAreNamed(): void {
        $this->assertSame([
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders'
        ], array_keys($this->requestApi('/api/functions')));
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function tokens(): iterable {
        yield 'to read' => [ self::API_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck'
        ] ];
        yield 'to write' => [ self::WRITE_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders'
        ] ];
    }

    /**
     * @param string[] $allowed
     */
    #[DataProvider('tokens')]
    public function testRightsOfTokenDecide(string $token, array $allowed): void {
        $this->client->request('GET', '/api/functions', server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', $token) ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($allowed, array_keys(json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR), true, true));
    }

    /**
     * What is announced must be what the portal does. A request may fail for other reasons, as it names no record.
     *
     * @param string[] $allowed
     */
    #[DataProvider('tokens')]
    public function testRequestsFollowTheAnnouncement(string $token, array $allowed): void {
        foreach(self::Requests as $function => [ $method, $uri ]) {
            $this->client->request($method, $uri, server: [
                'HTTP_AUTHORIZATION' => sprintf('Bearer %s', $token),
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => $method === 'PATCH' ? 'application/merge-patch+json' : 'application/json'
            ], content: '{}');

            $this->assertSame(in_array($function, $allowed, true), $this->client->getResponse()->getStatusCode() !== 403, $function);
        }
    }

    public function testFunctionsNeedToken(): void {
        $this->client->request('GET', '/api/functions');

        self::assertResponseStatusCodeSame(401);
    }
}
