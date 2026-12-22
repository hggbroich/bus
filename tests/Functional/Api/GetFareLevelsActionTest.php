<?php

namespace App\Tests\Functional\Api;

use App\Entity\FareLevel;
use PHPUnit\Framework\Attributes\DataProvider;

class GetFareLevelsActionTest extends ApiTestCase {

    /**
     * @return iterable<string, string[]>
     */
    public static function paths(): iterable {
        yield 'path' => [ '/api/fare-levels' ];
        yield 'path with former spelling' => [ '/api/far-levels' ];
    }

    /**
     * Orders refer to a fare level by its ID, so the list must name it even for a city no order uses.
     */
    #[DataProvider('paths')]
    public function testFareLevelsHaveIds(string $path): void {
        $expected = [ ];
        foreach($this->em()->getRepository(FareLevel::class)->findAll() as $fareLevel) {
            $expected[$fareLevel->getId()] = $fareLevel->getCity();
        }

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, array_column($this->requestApi($path), 'city', 'id'));
    }
}
