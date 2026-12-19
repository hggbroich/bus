<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Validator\Constraints\Collection;

/**
 * Writing needs a token with the right to write and the checksum of the last read. Errors come as problem details.
 */
class PatchOrderTest extends ApiTestCase {

    private const string WRITE_TOKEN = 'write-token-for-tests';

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

    public function testRequestWithoutTokenIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum() ], token: null);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTokenWithoutRightToWriteIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum() ], token: self::API_TOKEN);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testResponseIsOrderAsRead(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET confirmed_distance_to_school = 5 WHERE id = ?', [ $id ]);
        $this->em()->getConnection()->executeStatement('UPDATE student SET confirmed_distance_to_school = 0 WHERE external_id = ?', [ '90001' ]);
        $this->em()->clear();
        $read = $this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0];

        $this->patch($id, [ 'checksum' => $read['checksum'] ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $this->assertSameJson($read, $this->responseJson());
    }

    public function testOutdatedChecksumIsRejected(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->readChecksum();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_city = ? WHERE id = ?', [ 'Alsdorf', $id ]);

        $this->patch($id, [ 'checksum' => $checksum ]);

        self::assertResponseStatusCodeSame(412);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame('Die Bestellung wurde inzwischen geändert. Bitte neu abrufen.', $this->responseJson()['detail']);
    }

    public function testMissingChecksumIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'checksum' ], array_column($this->responseJson()['violations'], 'propertyPath'));
    }

    public function testChecksumOfWrongTypeIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => 5 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'checksum' ], array_column($this->responseJson()['violations'], 'propertyPath'));
    }

    public function testUnknownFieldIsRejected(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'iban' => self::OTHER_IBAN ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'iban' ], array_column($this->responseJson()['violations'], 'propertyPath'));
        $this->assertSame([ Collection::NO_SUCH_FIELD_ERROR ], array_column($this->responseJson()['violations'], 'code'));
    }

    public function testIdIsNotWritable(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'id' => $id + 1 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'id' ], array_column($this->responseJson()['violations'], 'propertyPath'));
    }

    public function testAllFaultyFieldsAreListed(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => 5, 'iban' => self::OTHER_IBAN ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'checksum', 'iban' ], array_column($this->responseJson()['violations'], 'propertyPath'));
    }

    /**
     * The order stays locked from the comparison of the checksum until saving. Meanwhile, the school may try again.
     */
    public function testLockedOrderAsksToTryAgain(): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->readChecksum();

        $this->client->disableReboot();
        $this->em()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM `order` WHERE id = ? FOR UPDATE', [ $id ]);

        try {
            $this->patch($id, [ 'checksum' => $checksum ]);
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertResponseStatusCodeSame(503);
        $this->assertNull(self::getContainer()->get('monolog.handler.nested')->getStream(), 'A locked order is no error, so nothing is logged.');
        self::assertResponseHeaderSame('Retry-After', '5');
    }

    public function testUnknownOrderIsNotFound(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id + 1, [ 'checksum' => $this->readChecksum() ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testRequestNeedsMergePatch(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum() ], contentType: 'application/json');

        self::assertResponseStatusCodeSame(415);
    }

    private function readChecksum(): string {
        return $this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0]['checksum'];
    }

    private function patch(int $id, array $body, string|null $token = self::WRITE_TOKEN, string $contentType = 'application/merge-patch+json'): void {
        $server = [ 'CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json' ];

        if($token !== null) {
            $server['HTTP_AUTHORIZATION'] = sprintf('Bearer %s', $token);
        }

        $this->client->request('PATCH', sprintf('/api/orders/%d', $id), server: $server, content: json_encode((object)$body, JSON_THROW_ON_ERROR));
    }

    private function responseJson(): array {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
