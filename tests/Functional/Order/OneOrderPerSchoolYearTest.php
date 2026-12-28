<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * A student gets one order per school year, as the ticket and the orders of siblings depend on it.
 */
class OneOrderPerSchoolYearTest extends FunctionalTestCase {

    public function testSecondOrderForSchoolYearIsRejectedByDatabase(): void {
        $this->createOrder('90001', null);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->createOrder('90001', null);
    }

    public function testOrderForOtherSchoolYearIsAccepted(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $this->createOrder('90001', null);

        $this->assertSame(2, $this->em()->getRepository(Order::class)->count());
    }

    public function testSchoolYearWithOrderIsRejectedInAdminArea(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->createOrder('90001', null);

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[schoolYear]' => '2026' ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Für dieses Kind gibt es in diesem Schuljahr bereits eine Bestellung.');
        $this->em()->clear();
        $this->assertSame(2025, $this->em()->find(Order::class, $id)->getSchoolYear());
    }
}
