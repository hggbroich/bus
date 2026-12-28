<?php

namespace App\Tests\Functional\Api;

use App\Settings\OrderSettings;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;

class GetOrderCheckActionTest extends ApiTestCase {

    /**
     * The school sees why an order is wrong and which other order is concerned. Reading leaves the order as it is.
     */
    public function testReasonsAreNamedAndNotStored(): void {
        $this->setCheckWindow('-1 day', '+1 day');
        $id = $this->createOrder()->getId();
        $otherId = $this->createOrder('90002', null)->getId();
        $before = $this->fetchOrderRow($id);

        $check = $this->requestApi(sprintf('/api/orders/%d/check', $id));

        $this->assertSame([
            'orderId' => $id,
            'isChecked' => true,
            'violations' => [ [
                'code' => 'orders.checks.self_included.message',
                'message' => 'Bei der Bestellung des Geschwisterkindes wurde das andere Kind nicht unter den Geschwistern aufgelistet.',
                'otherOrderId' => $otherId
            ] ]
        ], $check);
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    /**
     * The portal checks orders placed within the window only. No violation must not be taken for a correct order.
     */
    public function testOrderOutsideOfCheckWindowIsNotChecked(): void {
        $this->setCheckWindow('+1 day', '+2 days');
        $id = $this->createOrder()->getId();

        $this->assertSame([ 'orderId' => $id, 'isChecked' => false, 'violations' => [ ] ], $this->requestApi(sprintf('/api/orders/%d/check', $id)));
    }

    private function setCheckWindow(string $start, string $end): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->checkWindowStart = new DateTime($start);
        $orderSettings->checkWindowEnd = new DateTime($end);
        $settingsManager->save();
    }
}
