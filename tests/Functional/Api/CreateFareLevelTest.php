<?php

namespace App\Tests\Functional\Api;

use App\Entity\FareLevel;
use PHPUnit\Framework\Attributes\DataProvider;

class CreateFareLevelTest extends CreateApiTestCase {

    /**
     * A student may move to a city no student lived in before.
     */
    public function testStudentCanMoveToNewCity(): void {
        $this->post('/api/fare-levels', [ 'city' => ' Aachen ', 'level' => '3' ]);

        self::assertResponseStatusCodeSame(201);
        $fareLevel = $this->responseJson();
        $this->assertSame([ 'Aachen', 'Aachen', '3' ], [ $fareLevel['city'], $fareLevel['name'], $fareLevel['level'] ]);
        $this->assertContains($fareLevel, $this->requestApi('/api/fare-levels'));

        $checksum = $this->requestApi('/api/students/by-external-id/90001')['checksum'];
        $this->patchUri('/api/students/by-external-id/90001', [ 'checksum' => $checksum, 'city' => 'Aachen' ]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * Orders refer to an existing fare level, so it stays as it is.
     */
    public function testExistingFareLevelStays(): void {
        $this->post('/api/fare-levels', [ 'city' => 'würselen', 'level' => '9' ]);

        self::assertResponseStatusCodeSame(409);
        $this->em()->clear();
        $this->assertSame('1', $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Würselen' ])->getLevel());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function faultyValues(): iterable {
        yield 'no city' => [ [ 'level' => '3' ], 'city' ];
        yield 'empty level' => [ [ 'city' => 'Aachen', 'level' => ' ' ], 'level' ];
        yield 'invisible level' => [ [ 'city' => 'Aachen', 'level' => "\u{00a0}" ], 'level' ];
        yield 'unknown field' => [ [ 'city' => 'Aachen', 'level' => '3', 'price' => 1 ], 'price' ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(array $body, string $field): void {
        $this->post('/api/fare-levels', $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], $this->violatedFields());
    }

    public function testTokenNeedsRightToCreate(): void {
        $this->post('/api/fare-levels', [ 'city' => 'Aachen', 'level' => '3' ], self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(403);
    }
}
