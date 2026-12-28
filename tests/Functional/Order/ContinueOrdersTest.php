<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Entity\User;
use App\Order\Continuation\ContinueOrderMessage;
use App\Order\Continuation\ContinueOrderMessageHandler;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ContinueOrdersTest extends FunctionalTestCase {

    /**
     * Siblings with a ticket count, regardless of whether their order was placed or continued before.
     */
    public function testSiblingsWithOrderOfTheirOwnAreKept(): void {
        $erik = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();

        $this->continueOrder($erik);
        $this->continueOrder($lena);

        $erikOrder = $this->findNewOrder('Erik');
        $this->assertSame([ 'Lena' ], array_values($erikOrder->getSiblings()->map(fn($sibling) => $sibling->getFirstname())->toArray()));
        $this->assertSame('1. Kind', $erikOrder->getTicket()->getName());

        $lenaOrder = $this->findNewOrder('Lena');
        $this->assertSame([ 'Erik' ], array_values($lenaOrder->getSiblings()->map(fn($sibling) => $sibling->getFirstname())->toArray()));
        $this->assertSame('2. Kind', $lenaOrder->getTicket()->getName());
    }

    /**
     * A late order for the previous school year may have been placed recently. It does not count as an order for the
     * new school year.
     */
    public function testRecentOrderOfPreviousSchoolYearIsContinued(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertNotSame($id, $order->getId());
        $this->assertSame(2026, $order->getSchoolYear());
    }

    /**
     * Only orders of the previous school year are continued, even if the school year of an order is corrected after the
     * continuation started.
     */
    public function testOrderOfOtherSchoolYearIsNotContinued(): void {
        $id = $this->createOrder('90001', null, '-2 years', 2024)->getId();

        $this->continueOrder($id);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    public function testOrderIsNotContinuedIfStudentHasOrderForSchoolYear(): void {
        $id = $this->createOrder('90001', null, '-2 years', 2025)->getId();
        $this->createOrder('90001', null, '-1 year');

        $this->continueOrder($id);

        $this->assertSame(2, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    /**
     * Nobody changes the account when an order is continued, so its last change stays the one of the old order.
     */
    public function testLastChangeOfAccountIsKept(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement(
            'UPDATE `order` SET account_changed_at = ?, account_changed_via = ?, account_changed_by = ? WHERE id = ?',
            [ '2025-09-01 08:00:00', 'admin', 'admin@example.com', $id ]
        );
        $this->em()->clear();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame('2025-09-01 08:00:00', $order->getAccountChangedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('admin', $order->getAccountChangedVia());
        $this->assertSame('admin@example.com', $order->getAccountChangedBy());
    }

    /**
     * An unknown last change of the account stays unknown, as the continuation does not change the account.
     */
    public function testUnknownLastChangeOfAccountStaysUnknown(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement(
            'UPDATE `order` SET account_changed_at = NULL, account_changed_via = NULL, account_changed_by = NULL WHERE id = ?',
            [ $id ]
        );
        $this->em()->clear();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertNull($order->getAccountChangedAt());
        $this->assertNull($order->getAccountChangedVia());
        $this->assertNull($order->getAccountChangedBy());
    }

    /**
     * @return iterable<string, bool[]>
     */
    public static function siblingHasOrder(): iterable {
        yield 'without order' => [ false ];
        yield 'with order' => [ true ];
    }

    /**
     * Only students assigned to the parents may be listed in their order.
     */
    #[DataProvider('siblingHasOrder')]
    public function testSiblingsNoLongerAssignedToParentsAreRemoved(bool $siblingHasOrder): void {
        $id = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        if($siblingHasOrder) {
            $this->createOrder('90002', null);
        }
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'eltern@example.com' ])->removeAssociatedBorrower($this->findStudent('90002'));
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    /**
     * Siblings without a ticket do not count, so they are removed if they cannot get one.
     */
    public function testSiblingsWhoCannotGetTicketAreRemoved(): void {
        $id = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $this->findStudent('90002')->setConfirmedDistanceToSchool(1.0);
        $this->em()->flush();

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->minimumDistanceSekI = 3.5;
        $settingsManager->save();

        $this->continueOrder($id);

        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    /**
     * A sibling in the last grade gets no order and thus does not count, but must not keep the others from theirs.
     */
    public function testSiblingInLastGradeIsRemoved(): void {
        $id = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $this->findStudent('90002')->setGrade('Q2');
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    public function testOrderOfStudentWhoLeftIsNotContinued(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->findStudent('90001')->setStatus('Abgänger');
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertSame($id, $this->findNewOrder('Erik')->getId());
    }

    /**
     * Only siblings at other schools have a school. The school office thus can save a continued order.
     */
    public function testContinuedOrderCanBeEditedBySchool(): void {
        $this->continueOrder($this->createOrder('90001', '90002', '-1 year', 2025)->getId());
        $id = $this->findNewOrder('Erik')->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[busCompanyCustomerId]' => 'K-4711' ]));

        self::assertResponseRedirects();
        $this->assertSame('K-4711', $this->fetchOrderRow($id)['bus_company_customer_id']);
    }

    /**
     * The ticket depends on the order of birthdays, so all orders of a family must use the same ones.
     */
    public function testCurrentDataOfSiblingsIsUsed(): void {
        $id = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $this->findStudent('90002')->setFirstname('Lena Marie')->setBirthday(new DateTime('2010-07-08'));
        $this->em()->flush();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $sibling = $order->getSiblings()->first();
        $this->assertSame([ 'Lena Marie', '2010-07-08' ], [ $sibling->getFirstname(), $sibling->getBirthday()->format('Y-m-d') ]);
        $this->assertSame('2. Kind', $order->getTicket()->getName());
    }

    /**
     * Siblings in an ignored grade get no order, so they do not count for the ticket.
     */
    public function testSiblingsInIgnoredGradeAreRemoved(): void {
        $id = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $this->findStudent('90002')->setGrade('10A');
        $this->em()->flush();

        $this->continueOrder($id, [ '10A' ]);

        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    /**
     * @return iterable<string, bool[]>
     */
    public static function siblingWasAtOtherSchool(): iterable {
        yield 'not listed before' => [ false ];
        yield 'listed from the former school' => [ true ];
    }

    /**
     * Orders of a family list each other, regardless of whether parents ordered for a new child before the school
     * continued the orders of the others.
     */
    #[DataProvider('siblingWasAtOtherSchool')]
    public function testSiblingWithNewOrderIsAdded(bool $siblingWasAtOtherSchool): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        if($siblingWasAtOtherSchool) {
            $this->addAsSiblingAtOtherSchool($id, '90002');
        }
        $this->createOrder('90002', '90001');

        $this->continueOrder($id);

        $siblings = $this->findNewOrder('Erik')->getSiblings();
        $this->assertCount(1, $siblings);
        $this->assertSame('90002', $siblings->first()->getStudentAtSchool()?->getExternalId());
    }

    /**
     * Settings may change while a worker is running.
     */
    public function testWorkerUsesCurrentSettings(): void {
        $settings = self::getContainer()->get(OrderSettings::class);
        $this->assertSame([ '2' ], $settings->requiredStatusForOrder);

        $this->em()->getConnection()->executeStatement('UPDATE setting SET data = REPLACE(data, ?, ?)', [ '"requiredStatusForOrder":["2"]', '"requiredStatusForOrder":["Aktive"]' ]);
        $this->em()->clear();
        self::getContainer()->get('services_resetter')->reset();
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageReceivedEvent(new Envelope(new ContinueOrderMessage(0, [ ], 2026)), 'async'));

        $this->assertSame([ 'Aktive' ], $settings->requiredStatusForOrder);
    }

    /**
     * @param string[] $ignoreGrades
     */
    private function continueOrder(int $id, array $ignoreGrades = [ ]): void {
        self::getContainer()->get(ContinueOrderMessageHandler::class)(new ContinueOrderMessage($id, $ignoreGrades, 2026));
        $this->em()->clear();
    }

    private function findNewOrder(string $firstname): Order {
        return $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => $firstname ], [ 'id' => 'DESC' ]);
    }
}
