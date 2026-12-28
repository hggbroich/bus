<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;

abstract class WriteApiTestCase extends ApiTestCase {

    protected const string WRITE_TOKEN = 'write-token-for-tests';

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

    protected function readChecksum(): string {
        return $this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0]['checksum'];
    }

    protected function patch(int $id, array|string $body, string|null $token = self::WRITE_TOKEN, string $contentType = 'application/merge-patch+json'): void {
        $this->patchUri(sprintf('/api/orders/%d', $id), $body, $token, $contentType);
    }

    protected function patchUri(string $uri, array|string $body, string|null $token = self::WRITE_TOKEN, string $contentType = 'application/merge-patch+json'): void {
        $server = [ 'CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json' ];

        if($token !== null) {
            $server['HTTP_AUTHORIZATION'] = sprintf('Bearer %s', $token);
        }

        $this->client->request('PATCH', $uri, server: $server, content: is_string($body) ? $body : json_encode((object)$body, JSON_THROW_ON_ERROR));
    }

    protected function responseJson(): array {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return string[]
     */
    protected function violatedFields(): array {
        return array_column($this->responseJson()['violations'], 'propertyPath');
    }
}
