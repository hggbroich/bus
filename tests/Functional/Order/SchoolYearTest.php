<?php

namespace App\Tests\Functional\Order;

use App\Entity\Country;
use App\Entity\Order;
use App\Order\Continuation\ContinueOrderMessage;
use App\Order\Continuation\ContinueOrderMessageHandler;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class SchoolYearTest extends FunctionalTestCase {

    public function testOrderOfParentsGetsSchoolYearOfSettings(): void {
        $this->setSchoolYear(2027);

        $this->placeOrder();

        self::assertResponseRedirects('/orders');
        $this->assertSame(2027, $this->findNewOrder('Erik')->getSchoolYear());
    }

    public function testParentsSeeSchoolYearTheyOrderFor(): void {
        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');

        self::assertSelectorTextContains('body', 'Bestellungen für das Schuljahr 2026/27');
    }

    /**
     * Every order needs a school year, so parents cannot order as long as none is set.
     */
    public function testParentsCannotOrderWithoutSchoolYear(): void {
        $this->setSchoolYear(null);

        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');
        self::assertSelectorTextContains('body', 'Aktuell können keine Bestellungen erstellt werden.');

        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseRedirects('/orders');
    }

    public function testContinuedOrderGetsSchoolYearOfMessage(): void {
        $id = $this->createOrder('90001', null, '-1 year')->getId();
        $this->setSchoolYear(2027);

        $this->continueOrder($id, 2027);

        $this->assertSame(2027, $this->findNewOrder('Erik')->getSchoolYear());
    }

    /**
     * Ticket and fare level of a continued order are calculated with the current settings, so these must still belong
     * to the school year the continuation was started for.
     */
    public function testOrderIsNotContinuedIfSettingsBelongToOtherSchoolYear(): void {
        $id = $this->createOrder('90001', null, '-1 year')->getId();

        $this->continueOrder($id, 2027);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count());
    }

    public function testContinuationTakesSchoolYearFromSettings(): void {
        $this->createOrder('90001', null, '-1 year');
        $this->setSchoolYear(2027);

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/order/continue');
        self::assertSelectorTextContains('body', 'Fortgeschrieben werden die Bestellungen des Schuljahrs 2026/27. Die neuen Bestellungen gehören zum Schuljahr 2027/28.');

        $this->submitContinueForm($crawler);
        self::assertResponseRedirects();

        $bodies = $this->em()->getConnection()->fetchFirstColumn('SELECT body FROM messenger_messages');
        $this->assertCount(1, $bodies);
        $message = new PhpSerializer()->decode([ 'body' => $bodies[0] ])->getMessage();
        $this->assertInstanceOf(ContinueOrderMessage::class, $message);
        $this->assertSame(2027, $message->schoolYear);
    }

    /**
     * Only orders of the previous school year are continued, regardless of when they were placed.
     */
    public function testContinuationTakesOrdersOfPreviousSchoolYear(): void {
        $erik = $this->createOrder('90001', null, '-1 year')->getId();
        $this->createOrder('90002', null, schoolYear: 2025);
        $this->setSchoolYear(2027);

        $this->login('admin@example.com');
        $this->submitContinueForm($this->client->request('GET', '/admin/order/continue'));
        self::assertResponseRedirects();

        $bodies = $this->em()->getConnection()->fetchFirstColumn('SELECT body FROM messenger_messages');
        $this->assertCount(1, $bodies);
        $this->assertSame($erik, new PhpSerializer()->decode([ 'body' => $bodies[0] ])->getMessage()->orderId);
    }

    /**
     * The continuation starts only for the school year shown when the page was opened.
     */
    public function testContinuationIsRefusedIfSchoolYearChangedMeanwhile(): void {
        $this->createOrder('90001', null, '-1 year');
        $this->setSchoolYear(2027);

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/order/continue');
        $this->setSchoolYear(2028);
        $this->submitContinueForm($crawler);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Das Bestellschuljahr wurde inzwischen geändert. Bitte die Seite neu aufrufen.');
        $this->assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    public function testContinuationNeedsSchoolYear(): void {
        $this->createOrder('90001', null, '-1 year');
        $this->setSchoolYear(null);

        $this->login('admin@example.com');
        $this->submitContinueForm($this->client->request('GET', '/admin/order/continue'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bitte zuerst das Bestellschuljahr in den Einstellungen festlegen.');
        $this->assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    public function testOrderCreatedInAdminAreaGetsSchoolYearOfSettings(): void {
        $this->setSchoolYear(2027);

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/order/create');
        $this->client->submit($crawler->filter('form[name="choose_student_for_order"]')->form([
            'choose_student_for_order[student]' => (string)$this->findStudent('90002')->getId()
        ]));
        $crawler = $this->client->followRedirect();

        $this->assertSame('2027', $crawler->filter('form[name="Order"]')->form()['Order[schoolYear]']->getValue());
    }

    public function testSchoolYearCanBeCorrectedInAdminArea(): void {
        $id = $this->createOrder()->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[schoolYear]' => '2025' ]));
        self::assertResponseRedirects();

        $this->assertSame(2025, $this->em()->find(Order::class, $id)->getSchoolYear());
        $this->client->request('GET', sprintf('/admin/order/%d', $id));
        self::assertSelectorTextContains('body', '2025/26');
    }

    private function setSchoolYear(int|null $schoolYear): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->schoolYear = $schoolYear;
        $settingsManager->save();
    }

    private function placeOrder(): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form([
            'order[depositorFirstname]' => 'Erika',
            'order[depositorLastname]' => 'Mustermann',
            'order[depositorBirthday]' => '1980-01-01',
            'order[depositorStreet]' => 'Lindenweg',
            'order[depositorHouseNumber]' => '4',
            'order[depositorPlz]' => '52146',
            'order[depositorCity]' => 'Würselen',
            'order[depositorCountry]' => (string)$this->em()->getRepository(Country::class)->findOneBy([ 'isoCode' => 'DE' ])->getId(),
            'order[depositorPhoneNumber]' => '02405 1234567',
            'order[depositorEmail]' => 'erika@example.com',
            'order[iban]' => self::IBAN
        ]);
        $form['order[siblings][0][confirm]']->tick();
        $form['order[confirm]']->tick();
        $this->client->submit($form);
    }

    private function submitContinueForm(Crawler $crawler): void {
        $this->client->submit($crawler->filter('form')->last()->form());
    }

    private function continueOrder(int $id, int $schoolYear): void {
        self::getContainer()->get(ContinueOrderMessageHandler::class)(new ContinueOrderMessage($id, [ ], $schoolYear));
        $this->em()->clear();
    }

    private function findNewOrder(string $firstname): Order {
        return $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => $firstname ], [ 'id' => 'DESC' ]);
    }
}
