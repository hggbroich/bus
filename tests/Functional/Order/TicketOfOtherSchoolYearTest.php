<?php

namespace App\Tests\Functional\Order;

use App\Entity\FareLevel;
use App\Entity\Order;
use App\Entity\Ticket;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The settings belong to the school year parents order for. Ticket and fare level of orders of other school years are
 * therefore never calculated, the school chooses them.
 */
class TicketOfOtherSchoolYearTest extends FunctionalTestCase {

    public function testTicketAndFareLevelOfOtherSchoolYearAreKeptIfCityChanges(): void {
        $id = $this->createOrder(schoolYear: 2025)->getId();
        $row = $this->fetchOrderRow($id);

        $this->em()->find(Order::class, $id)->setCity('Alsdorf');
        $this->em()->flush();

        $changedRow = $this->fetchOrderRow($id);
        $this->assertSame('Alsdorf', $changedRow['city']);
        $this->assertSame($row['ticket_id'], $changedRow['ticket_id']);
        $this->assertSame($row['fare_level_id'], $changedRow['fare_level_id']);
    }

    public function testTicketOfOtherSchoolYearIsKeptIfSiblingIsRemoved(): void {
        $id = $this->createOrder('90002', '90001', schoolYear: 2025)->getId();
        $this->assertSame('2. Kind', $this->em()->find(Order::class, $id)->getTicket()->getName());

        $order = $this->em()->find(Order::class, $id);
        $order->removeSibling($order->getSiblings()->first());
        $this->em()->flush();
        $this->em()->clear();

        $this->assertSame('2. Kind', $this->em()->find(Order::class, $id)->getTicket()->getName());
    }

    /**
     * A new order may be entered for another school year, so the fare level can be chosen when creating it.
     */
    public function testFareLevelCanBeChosenForNewOrderOfOtherSchoolYear(): void {
        $this->createOrderInAdminArea('2025', '2. Kind');
        self::assertResponseRedirects();

        $order = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Erik' ]);
        $this->assertSame(2025, $order->getSchoolYear());
        $this->assertSame('Alsdorf', $order->getFareLevel()->getCity());
        $this->assertSame('2. Kind', $order->getTicket()->getName());
    }

    /**
     * The export needs a ticket, which the portal does not calculate for other school years.
     */
    public function testNewOrderOfOtherSchoolYearNeedsTicket(): void {
        $this->createOrderInAdminArea('2025');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte ein Ticket auswählen.');
        $this->assertSame(0, $this->em()->getRepository(Order::class)->count());
    }

    /**
     * Removing the ticket of an order changes no data the ticket depends on, so the portal would not assign a new one.
     */
    public function testTicketOfOrderCannotBeRemovedInAdminArea(): void {
        $id = $this->createOrder()->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[ticket]' => '' ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte ein Ticket auswählen.');
        $this->em()->clear();
        $this->assertNotNull($this->em()->find(Order::class, $id)->getTicket());
    }

    public function testFareLevelOfNewOrderOfSchoolYearOfSettingsIsCalculated(): void {
        $this->createOrderInAdminArea('2026');
        self::assertResponseRedirects();

        $order = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Erik' ]);
        $this->assertSame('Würselen', $order->getFareLevel()->getCity());
        $this->assertSame('1. Kind', $order->getTicket()->getName());
    }

    /**
     * A corrected school year may bring an order into the school year parents order for, whose rules apply then.
     */
    public function testTicketAndFareLevelAreAssignedIfSchoolYearIsCorrectedToSchoolYearOfSettings(): void {
        $id = $this->createOrder(schoolYear: 2025)->getId();
        $this->assignOtherTicketAndFareLevel($id);

        $this->em()->find(Order::class, $id)->setSchoolYear(2026);
        $this->em()->flush();
        $this->em()->clear();

        $order = $this->em()->find(Order::class, $id);
        $this->assertSame('1. Kind', $order->getTicket()->getName());
        $this->assertSame('Würselen', $order->getFareLevel()->getCity());
    }

    public function testFareLevelOfOtherSchoolYearCanBeChosenInAdminArea(): void {
        $id = $this->createOrder(schoolYear: 2025)->getId();
        $alsdorf = $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Alsdorf' ])->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[fareLevel]' => (string)$alsdorf ]));
        self::assertResponseRedirects();

        $this->assertSame('Alsdorf', $this->em()->find(Order::class, $id)->getFareLevel()->getCity());
    }

    public function testFareLevelOfSchoolYearOfSettingsCannotBeChosenInAdminArea(): void {
        $id = $this->createOrder()->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));

        $this->assertSame('disabled', $crawler->filter('select[name="Order[fareLevel]"]')->attr('disabled'));
    }

    private function createOrderInAdminArea(string $schoolYear, string|null $ticket = null): void {
        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/order/create');
        $this->client->submit($crawler->filter('form[name="choose_student_for_order"]')->form([
            'choose_student_for_order[student]' => (string)$this->findStudent('90001')->getId()
        ]));
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->filter('form[name="Order"]')->form([
            'Order[schoolYear]' => $schoolYear,
            'Order[ticket]' => $ticket === null ? '' : (string)$this->em()->getRepository(Ticket::class)->findOneBy([ 'name' => $ticket ])->getId(),
            'Order[fareLevel]' => (string)$this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Alsdorf' ])->getId(),
            'Order[depositorFirstname]' => 'Erika',
            'Order[depositorLastname]' => 'Mustermann',
            'Order[depositorBirthday]' => '1980-01-01',
            'Order[depositorStreet]' => 'Lindenweg',
            'Order[depositorHouseNumber]' => '4',
            'Order[depositorPlz]' => '52146',
            'Order[depositorCity]' => 'Würselen',
            'Order[depositorPhoneNumber]' => '+4924051234567',
            'Order[depositorEmail]' => 'erika@example.com',
            'Order[iban]' => self::IBAN
        ]));
    }
}
