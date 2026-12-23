<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;

abstract class CreateApiTestCase extends WriteApiTestCase {

    protected const string CREATE_TOKEN = 'create-token-for-tests';

    protected function setUp(): void {
        parent::setUp();

        $this->em()->persist(
            new ApiAccessToken()
                ->setUser($this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]))
                ->setAccessToken(self::CREATE_TOKEN)
                ->setDescription('Token zum Anlegen und Löschen')
                ->setCanWrite(true)
                ->setCanCreateAndDelete(true)
        );
        $this->em()->flush();
    }

    protected function post(string $uri, array $body, string|null $token = self::CREATE_TOKEN): void {
        $this->client->request('POST', $uri, server: [ ...$this->headers($token), 'CONTENT_TYPE' => 'application/json' ], content: json_encode((object)$body, JSON_THROW_ON_ERROR));
    }

    protected function delete(string $uri, string|null $ifMatch, string|null $token = self::CREATE_TOKEN): void {
        $this->client->request('DELETE', $uri, server: [ ...$this->headers($token), ...$ifMatch === null ? [ ] : [ 'HTTP_IF_MATCH' => $ifMatch ] ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string|null $token): array {
        return [ 'HTTP_ACCEPT' => 'application/json', ...$token === null ? [ ] : [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', $token) ] ];
    }
}
