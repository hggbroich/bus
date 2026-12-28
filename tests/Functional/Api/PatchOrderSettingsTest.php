<?php

namespace App\Tests\Functional\Api;

use App\Entity\ApiAccessToken;
use App\Entity\User;
use App\Order\Continuation\ContinueOrderMessage;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;

class PatchOrderSettingsTest extends CreateApiTestCase {

    private const string Uri = '/api/order-settings';

    private const string SETTINGS_TOKEN = 'settings-token-for-tests';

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
     * The school prepares the new school year in one step. Rules it did not send stay.
     */
    public function testNewSchoolYearIsPrepared(): void {
        $before = $this->requestApi(self::Uri);
        $values = [
            'schoolYear' => 2027, 'windowStart' => '2027-04-01', 'windowEnd' => '2027-05-31', 'checkWindowStart' => '2027-04-01',
            'checkWindowEnd' => '2027-06-30', 'effectiveDate' => '2027-08-01', 'minimumDistanceSekI' => 3.5, 'minimumDistanceSekII' => 5
        ];

        $this->patchSettings([ 'checksum' => $before['checksum'], ...$values ]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->responseJson();
        $this->assertSameJson($this->requestApi(self::Uri), $response);
        $dates = array_map(fn(string $value): string => $this->expectedDate($value), array_filter($values, is_string(...)));
        $expected = [ ...$before, ...$values, ...$dates, 'minimumDistanceSekII' => 5.0, 'checksum' => $response['checksum'] ];
        $this->assertEquals($expected, $response);
        $this->assertNotSame($before['checksum'], $response['checksum']);
    }

    public function testWindowCanBeClosed(): void {
        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'windowStart' => null, 'windowEnd' => null ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertNull($this->requestApi(self::Uri)['windowStart']);
    }

    /**
     * The distances of the students have one decimal place as well.
     */
    public function testMinimumDistancesAreRounded(): void {
        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'minimumDistanceSekI' => 3.46, 'minimumDistanceSekII' => null ]);

        self::assertResponseStatusCodeSame(200);
        $settings = $this->requestApi(self::Uri);
        $this->assertSame([ 3.5, null ], [ $settings['minimumDistanceSekI'], $settings['minimumDistanceSekII'] ]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function faultyValues(): iterable {
        yield 'school year' => [ [ 'schoolYear' => 27 ], 'schoolYear' ];
        yield 'date' => [ [ 'effectiveDate' => '2027-02-30' ], 'effectiveDate' ];
        yield 'no effective date' => [ [ 'effectiveDate' => null ], 'effectiveDate' ];
        yield 'end before start' => [ [ 'windowStart' => '2027-05-01', 'windowEnd' => '2027-04-01' ], 'windowEnd' ];
        yield 'start after stored end' => [ [ 'windowStart' => '2099-01-01' ], 'windowEnd' ];
        yield 'negative distance' => [ [ 'minimumDistanceSekI' => -1 ], 'minimumDistanceSekI' ];
        yield 'rule of the school' => [ [ 'legalAge' => 21 ], 'legalAge' ];
        yield 'no checksum' => [ [ 'checksum' => null ], 'checksum' ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(array $values, string $field): void {
        $before = $this->requestApi(self::Uri);

        $this->patchSettings([ 'checksum' => $before['checksum'], ...$values ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], $this->violatedFields());
        $this->assertSame($before, $this->requestApi(self::Uri));
    }

    public function testOutdatedChecksumIsRejected(): void {
        $checksum = $this->readSettingsChecksum();
        $this->patchSettings([ 'checksum' => $checksum, 'schoolYear' => 2027 ]);

        $this->patchSettings([ 'checksum' => $checksum, 'schoolYear' => 2028 ]);

        self::assertResponseStatusCodeSame(412);
        $this->assertSame(2027, $this->requestApi(self::Uri)['schoolYear']);
    }

    /**
     * All orders of one run must be continued with the same rules. The check has its own window.
     */
    public function testRulesStayWhileContinuationRuns(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ContinueOrderMessage($id, [ ], 2026));

        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'minimumDistanceSekI' => 9 ]);
        self::assertResponseStatusCodeSame(409);

        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'schoolYear' => 2026, 'checkWindowStart' => '2026-04-01' ]);
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * A worker may have the last order already, or try it again later.
     */
    public function testRulesStayUntilLastOrderIsDone(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ContinueOrderMessage($id, [ ], 2026));
        $this->em()->getConnection()->executeStatement('UPDATE messenger_messages SET delivered_at = NOW()');

        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'minimumDistanceSekI' => 9 ]);

        self::assertResponseStatusCodeSame(409);
    }

    /**
     * The API does not set the school, so only the admin area can complete new settings.
     */
    public function testIncompleteSettingsAreReported(): void {
        $this->em()->getConnection()->executeStatement('DELETE FROM setting');

        $this->patchSettings([ 'checksum' => $this->readSettingsChecksum(), 'schoolYear' => 2027 ]);

        self::assertResponseStatusCodeSame(409);
        $this->assertStringContainsString('Admin-Bereich', $this->responseJson()['detail']);
    }

    /**
     * Another request holds the settings, so this one must wait and compare again.
     */
    public function testLockedSettingsAreReported(): void {
        $checksum = $this->readSettingsChecksum();
        $this->client->disableReboot();
        $this->em()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM setting FOR UPDATE');

        try {
            $this->patchSettings([ 'checksum' => $checksum, 'schoolYear' => 2027 ]);
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Retry-After', '5');
    }

    /**
     * Taking the right to write from a token stops every change, whatever else the token may do.
     */
    public function testRightToChangeSettingsNeedsRightToWrite(): void {
        $checksum = $this->readSettingsChecksum();
        $this->em()->getConnection()->executeStatement('UPDATE api_access_token SET can_write = 0');

        $this->patchSettings([ 'checksum' => $checksum, 'schoolYear' => 2027 ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTokenNeedsRightToChangeSettings(): void {
        $this->patchUri(self::Uri, [ 'checksum' => $this->readSettingsChecksum(), 'schoolYear' => 2027 ], self::CREATE_TOKEN);

        self::assertResponseStatusCodeSame(403);
        $this->assertSame(2026, $this->requestApi(self::Uri)['schoolYear']);
    }

    private function patchSettings(array $body): void {
        $this->patchUri(self::Uri, $body, self::SETTINGS_TOKEN);
    }

    private function readSettingsChecksum(): string {
        return $this->requestApi(self::Uri)['checksum'];
    }
}
