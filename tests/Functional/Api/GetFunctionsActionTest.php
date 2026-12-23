<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;

class GetFunctionsActionTest extends CreateApiTestCase {

    private const string SETTINGS_TOKEN = 'settings-token-for-tests';

    private const array Requests = [
        'changeOrders' => [ 'PATCH', '/api/orders/0' ],
        'changeStudents' => [ 'PATCH', '/api/students/by-external-id/0' ],
        'createStudents' => [ 'POST', '/api/students' ],
        'deleteStudents' => [ 'DELETE', '/api/students/by-external-id/0' ],
        'createFareLevels' => [ 'POST', '/api/fare-levels' ],
        'createOrders' => [ 'POST', '/api/orders' ],
        'deleteOrders' => [ 'DELETE', '/api/orders/0' ],
        'startContinuation' => [ 'POST', '/api/continuations' ],
        'startOrderCheck' => [ 'POST', '/api/order-checks' ],
        'changeOrderSettings' => [ 'PATCH', '/api/order-settings' ]
    ];

    protected function setUp(): void {
        parent::setUp();

        $this->em()->persist(
            new ApiAccessToken()
                ->setUser($this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]))
                ->setAccessToken(self::SETTINGS_TOKEN)
                ->setDescription('Token für Einstellungen')
                ->setCanWrite(true)
                ->setCanChangeSettings(true)
        );
        $this->em()->flush();
    }

    /**
     * The software of the school looks for these names, so they must not change.
     */
    public function testFunctionsAreNamed(): void {
        $this->assertSame([
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders',
            'changeStudents', 'clearStudentEmail', 'createStudents', 'deleteStudents', 'createFareLevels', 'createOrders',
            'deleteOrders', 'changeSchoolYearOfOrders', 'excludeFromContinuation', 'readContinuation', 'startContinuation',
            'startOrderCheck', 'changeOrderSettings'
        ], array_keys($this->requestApi('/api/functions')));
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function tokens(): iterable {
        yield 'to read' => [ self::API_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck',
            'readContinuation'
        ] ];
        yield 'to write' => [ self::WRITE_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders',
            'changeStudents', 'clearStudentEmail', 'excludeFromContinuation', 'readContinuation', 'startOrderCheck'
        ] ];
        yield 'to create and delete' => [ self::CREATE_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders',
            'changeStudents', 'clearStudentEmail', 'createStudents', 'deleteStudents', 'createFareLevels', 'createOrders',
            'deleteOrders', 'changeSchoolYearOfOrders', 'excludeFromContinuation', 'readContinuation', 'startContinuation',
            'startOrderCheck'
        ] ];
        yield 'to change settings' => [ self::SETTINGS_TOKEN, [
            'readSchoolYear', 'readSingleRecords', 'readProducts', 'readOrderSettings', 'readOrderCheck', 'changeOrders',
            'changeStudents', 'clearStudentEmail', 'excludeFromContinuation', 'readContinuation', 'startOrderCheck',
            'changeOrderSettings'
        ] ];
    }

    /**
     * @param string[] $allowed
     */
    #[DataProvider('tokens')]
    public function testRightsOfTokenDecide(string $token, array $allowed): void {
        $this->client->request('GET', '/api/functions', server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', $token) ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($allowed, array_keys($this->responseJson(), true, true));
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
