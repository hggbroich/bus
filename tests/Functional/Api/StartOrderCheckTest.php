<?php

namespace App\Tests\Functional\Api;

use App\Settings\OrderSettings;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;

class StartOrderCheckTest extends CreateApiTestCase {

    public function testOrdersInCheckWindowAreChecked(): void {
        $this->setCheckWindow(new DateTime('-1 month'), new DateTime('+1 month'));
        $this->createOrder('90001', null);
        $this->createOrder('90002', null, '-1 year', 2025);

        $this->client->request('POST', '/api/order-checks', server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::WRITE_TOKEN), 'HTTP_ACCEPT' => 'application/json' ]);

        self::assertResponseStatusCodeSame(202);
        $this->assertSame([ 'count' => 1 ], $this->responseJson());
    }

    /**
     * Nothing is checked then, which must not look like a check without findings.
     */
    public function testMissingCheckWindowIsReported(): void {
        $this->setCheckWindow(null, null);

        $this->post('/api/order-checks', [ ], self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(409);
    }

    public function testTokenNeedsRightToWrite(): void {
        $this->post('/api/order-checks', [ ], self::API_TOKEN);

        self::assertResponseStatusCodeSame(403);
    }

    private function setCheckWindow(DateTime|null $start, DateTime|null $end): void {
        $settings = self::getContainer()->get(OrderSettings::class);
        $settings->checkWindowStart = $start;
        $settings->checkWindowEnd = $end;
        self::getContainer()->get(SettingsManagerInterface::class)->save($settings);
    }
}
