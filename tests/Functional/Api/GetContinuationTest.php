<?php

namespace App\Tests\Functional\Api;

use App\Audit\AuditSecurityProvider;
use App\Order\Continuation\ContinueOrderMessage;
use App\Order\Continuation\ContinueOrderMessageHandler;
use App\Settings\OrderSettings;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class GetContinuationTest extends ApiTestCase {

    private const string Uri = '/api/continuations/2026';

    /**
     * The preview promises what the continuation does. Afterwards it names the new order.
     */
    public function testPossibleOrderIsContinued(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->assertSame([ [ 'orderId' => $id, 'studentExternalId' => '90001', 'state' => 'possible', 'newOrderId' => null, 'reasons' => [ ] ] ], $this->requestApi(self::Uri)['orders']);

        self::getContainer()->get(ContinueOrderMessageHandler::class)(new ContinueOrderMessage($id, [ ], 2026));

        $row = $this->requestApi(self::Uri)['orders'][0];
        $this->assertSame('ordered', $row['state']);
        $this->assertSame(2026, $this->requestApi(sprintf('/api/orders/%d', $row['newOrderId']))['schoolYear']);

        $this->em()->getConnection()->executeStatement('DELETE FROM `order` WHERE id = ?', [ $row['newOrderId'] ]);
        $this->assertSame('done', $this->requestApi(self::Uri)['orders'][0]['state']);
    }

    public function testReasonsAreNamed(): void {
        $erik = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $lena = $this->createOrder('90002', null, schoolYear: 2025)->getId();
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE `order` SET created_by = ? WHERE id = ?', [ 'weg@example.com', $erik ]);
        $connection->executeStatement('UPDATE student SET grade = ?, city = ? WHERE external_id = ?', [ 'Q2', 'Aachen', '90002' ]);

        $rows = array_column($this->requestApi(self::Uri)['orders'], null, 'orderId');

        $this->assertSame([ 'impossible', 'impossible' ], [ $rows[$erik]['state'], $rows[$lena]['state'] ]);
        $this->assertSame([ 'orders.continuation.reasons.account_missing' ], array_column($rows[$erik]['reasons'], 'code'));
        $this->assertContains('orders.continuation.reasons.no_fare_level', array_column($rows[$lena]['reasons'], 'code'));
        $this->assertContains('Für den Ort Aachen gibt es keine Preisstufe.', array_column($rows[$lena]['reasons'], 'message'));
    }

    /**
     * Employees leave and tokens are replaced. The orders of the school are continued nevertheless.
     */
    #[TestWith([ AuditSecurityProvider::Api ])]
    #[TestWith([ AuditSecurityProvider::Admin ])]
    public function testOrderOfSchoolNeedsNoUser(string $origin): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?, created_via = ? WHERE id = ?', [ 'weg@example.com', $origin, $id ]);

        $row = $this->requestApi(self::Uri)['orders'][0];

        $this->assertSame([ $id, 'possible', [ ] ], [ $row['orderId'], $row['state'], $row['reasons'] ]);
    }

    public function testExcludedOrdersAreShown(): void {
        $erik = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->createOrder('90002', null, schoolYear: 2025);
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE `order` SET excluded_from_continuation = 1 WHERE id = ?', [ $erik ]);
        $connection->executeStatement('UPDATE student SET grade = ? WHERE external_id = ?', [ '10A', '90002' ]);

        $states = array_column($this->requestApi(self::Uri . '?excludeGrades[]=10A')['orders'], 'state');

        $this->assertSame([ 'excluded', 'excluded' ], $states);
    }

    /**
     * The continuation runs in the background, so the school must see whether orders are still to come.
     */
    public function testWaitingOrdersAreCounted(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ContinueOrderMessage($id, [ ], 2026));
        $bus->dispatch(new ContinueOrderMessage($id, [ ], 2025));

        $response = $this->requestApi(self::Uri);

        $this->assertSame([ 1, 0 ], [ $response['waiting'], $response['failed'] ]);
    }

    /**
     * The result is not complete before the last order is done, even if a worker has it already or tries it again later.
     */
    public function testOrdersInProgressAndToBeTriedAgainAreCounted(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ContinueOrderMessage($id, [ ], 2026));
        $this->em()->getConnection()->executeStatement('UPDATE messenger_messages SET delivered_at = NOW()');
        $bus->dispatch(new ContinueOrderMessage($id, [ ], 2026), [ new DelayStamp(60000) ]);

        $this->assertSame(2, $this->requestApi(self::Uri)['waiting']);

        $this->em()->getConnection()->executeStatement('UPDATE messenger_messages SET queue_name = ?', [ 'failed' ]);
        $response = $this->requestApi(self::Uri);
        $this->assertSame([ 0, 2 ], [ $response['waiting'], $response['failed'] ]);
    }

    /**
     * Outside the window nothing is continued, which is no reason of a single order.
     */
    public function testClosedWindowIsShown(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $this->assertTrue($this->requestApi(self::Uri)['isWindowOpen']);
        $settings = self::getContainer()->get(OrderSettings::class);
        $settings->windowEnd = new DateTime('yesterday');
        self::getContainer()->get(SettingsManagerInterface::class)->save($settings);

        $response = $this->requestApi(self::Uri);

        $this->assertFalse($response['isWindowOpen']);
        $this->assertSame('possible', $response['orders'][0]['state']);
    }

    /**
     * The settings belong to one school year, so the portal knows nothing about the requirements of others.
     */
    public function testOtherSchoolYearIsRefused(): void {
        $this->client->request('GET', '/api/continuations/2025', server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::API_TOKEN) ]);

        self::assertResponseStatusCodeSame(409);
    }
}
