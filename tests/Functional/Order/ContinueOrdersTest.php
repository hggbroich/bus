<?php

namespace App\Tests\Functional\Order;

use App\Audit\AuditSecurityProvider;
use App\Entity\Order;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Student;
use App\Entity\User;
use App\Order\Continuation\ContinueOrderMessage;
use App\Order\Continuation\ContinueOrderMessageHandler;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
     * Parents may delete the order a continuation placed for them. It stays deleted when the school continues the
     * orders again.
     */
    public function testDeletedOrderIsNotContinuedAgain(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->continueOrder($id);
        $newOrder = $this->findNewOrder('Erik');
        $this->assertNotNull($this->em()->find(Order::class, $id)->getContinuedAt());
        $this->assertNull($newOrder->getContinuedAt());

        $this->em()->remove($newOrder);
        $this->em()->flush();
        $this->continueOrder($id);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    /**
     * An order parents placed themselves for the school year stays deleted as well.
     */
    public function testDeletedOrderOfParentsIsNotReplacedByContinuation(): void {
        $id = $this->createOrder('90001', null, '-2 years', 2025)->getId();
        $placed = $this->createOrder('90001', null, '-1 year');
        $this->continueOrder($id);

        $this->em()->remove($this->em()->find(Order::class, $placed->getId()));
        $this->em()->flush();
        $this->continueOrder($id);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    /**
     * Continuing an order or deleting the new one marks the old order, but this is no change parents or the school made.
     */
    public function testLastChangeOfOldOrderStays(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $lastChange = [ 'updated_at' => '2025-09-01 08:00:00', 'updated_by' => 'eltern@example.com' ];
        $this->em()->getConnection()->update('`order`', $lastChange, [ 'id' => $id ]);

        $this->continueOrder($id);
        $row = $this->fetchOrderRow($id);
        $this->assertNotNull($row['continued_at']);
        $this->assertSame($lastChange, array_intersect_key($row, $lastChange));

        $this->em()->getConnection()->update('`order`', [ 'continued_at' => null ], [ 'id' => $id ]);
        $this->em()->remove($this->findNewOrder('Erik'));
        $this->em()->flush();
        $row = $this->fetchOrderRow($id);
        $this->assertNotNull($row['continued_at']);
        $this->assertSame($lastChange, array_intersect_key($row, $lastChange));
    }

    /**
     * A student skipped in one run may be continued in a later one, for example once the school no longer excludes the
     * grade.
     */
    public function testSkippedOrderIsContinuedLater(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->continueOrder($id, [ '07A' ]);
        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());

        $this->continueOrder($id);

        $this->assertSame(2026, $this->findNewOrder('Erik')->getSchoolYear());
    }

    /**
     * The continuation is done with the order of one school year only, so a corrected school year opens it again.
     */
    public function testOrderWithCorrectedSchoolYearIsContinuedAgain(): void {
        $id = $this->createOrder('90001', null, '-2 years', 2024)->getId();
        $this->em()->find(Order::class, $id)->setContinuedAt(new DateTime('-1 year'));
        $this->em()->flush();

        $this->em()->find(Order::class, $id)->setSchoolYear(2025);
        $this->em()->flush();
        $this->continueOrder($id);

        $this->assertSame(2026, $this->findNewOrder('Erik')->getSchoolYear());
    }

    /**
     * A student who does not meet the requirements yet may be continued in a later run, once the school confirmed the
     * distance.
     */
    public function testOrderOfStudentWithoutRequirementsIsContinuedLater(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->findStudent('90001')->setConfirmedDistanceToSchool(1.0);
        $this->em()->flush();

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->minimumDistanceSekI = 3.5;
        $settingsManager->save();

        $this->continueOrder($id);
        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());

        $this->findStudent('90001')->setConfirmedDistanceToSchool(4.0);
        $this->em()->flush();
        $this->continueOrder($id);

        $this->assertSame(2026, $this->findNewOrder('Erik')->getSchoolYear());
    }

    /**
     * Whoever deletes an order wants none from the continuation either, even if it skipped the child so far.
     */
    public function testOrderDeletedBeforeContinuationIsNotPlacedAgain(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $placed = $this->createOrder('90001', null);

        $this->em()->remove($placed);
        $this->em()->flush();
        $this->continueOrder($id);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    /**
     * Parents who delete an order they placed themselves want none from the continuation either, even if it skipped
     * the child so far.
     */
    public function testOrderDeletedByParentsIsNotContinuedLater(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $placed = $this->createOrder('90001', null);

        $this->removeOrder($placed);
        $this->continueOrder($id);

        $this->assertSame(1, $this->em()->getRepository(Order::class)->count([ 'firstname' => 'Erik' ]));
    }

    /**
     * A sibling whose continued order the parents deleted gets no ticket, so it no longer counts for the ticket of the
     * other child.
     */
    public function testSiblingWithDeletedOrderIsRemoved(): void {
        $erik = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();
        $this->continueOrder($lena);
        $this->em()->remove($this->findNewOrder('Lena'));
        $this->em()->flush();

        $this->continueOrder($erik);

        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    /**
     * The school office orders for parents who do not use the portal. It stays the owner of the new order. Nobody may
     * have completed the profile, so data missing there comes from the previous order.
     */
    public function testOrderOfSchoolOfficeIsContinued(): void {
        $id = $this->createOrderOfSchoolOffice('90001', '90002');
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET bus_company_customer_id = ? WHERE id = ?', [ 'K-4711', $id ]);
        $this->emptyProfile('90001');
        $this->setMinimumDistance(5.0);
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'admin@example.com' ])->setRoles([ 'ROLE_USER', 'ROLE_ORDER_ADMIN' ]);
        $this->em()->flush();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame([ 2026, 'admin@example.com' ], [ $order->getSchoolYear(), $order->getCreatedBy() ]);
        $this->assertSame([ 'S1', 990002, 5.1, 6.2 ], [ $order->getStop()?->getExternalId(), $order->getPublicSchool()?->getSchoolNumber(), $order->getConfirmedDistanceToSchool(), $order->getConfirmedDistanceToPublicSchool() ]);
        $this->assertSame([ 'K-4711', 'monatlich' ], [ $order->getBusCompanyCustomerId(), $order->getPaymentInterval()?->name ]);
        $this->assertSame([ '4', 52146 ], [ $order->getHouseNumber(), $order->getPlz() ]);
        $this->assertSame(self::IBAN, $this->decrypt($this->fetchOrderRow($order->getId())['encrypted_iban']));
        $this->assertSame([ 'Lena' ], array_values($order->getSiblings()->map(fn($sibling) => $sibling->getFirstname())->toArray()));
        $this->assertNotNull($this->em()->find(Order::class, $id)->getContinuedAt());

        $this->continueOrder($lena);
        $this->assertSame([ 'Erik' ], array_values($this->findNewOrder('Lena')->getSiblings()->map(fn($sibling) => $sibling->getFirstname())->toArray()));
    }

    /**
     * The school keeps the profile up to date, so its data takes precedence over the previous order.
     */
    public function testProfileTakesPrecedenceOverOrderOfSchoolOffice(): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $stop = new Stop()->setExternalId('S2')->setName('Würselen Bahnhof')->setLatitude(50.82)->setLongitude(6.14);
        $school = new School()->setSchoolNumber(990005)->setName('Testgymnasium Aachen')->setAddress('Schulstraße 3')->setCity('Aachen')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(true);
        $this->em()->persist($stop);
        $this->em()->persist($school);
        $this->findStudent('90001')->setStop($stop)->setPublicSchool($school)->setConfirmedDistanceToSchool(4.4)->setConfirmedDistanceToPublicSchool(0);
        $this->em()->flush();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame([ 'S2', 990005, 4.4, 0.0 ], [ $order->getStop()?->getExternalId(), $order->getPublicSchool()?->getSchoolNumber(), $order->getConfirmedDistanceToSchool(), $order->getConfirmedDistanceToPublicSchool() ]);
    }

    /**
     * @return iterable<string, array{callable(Student): mixed}>
     */
    public static function moves(): iterable {
        yield 'other street' => [ fn(Student $student): Student => $student->setStreet('Ahornweg')->setHouseNumber('')->setPlz(null) ];
        yield 'other city' => [ fn(Student $student): Student => $student->setCity('Alsdorf') ];
        yield 'other house number' => [ fn(Student $student): Student => $student->setHouseNumber('99') ];
        yield 'other postal code' => [ fn(Student $student): Student => $student->setPlz(52477) ];
    }

    /**
     * House number, stop, public school and distances of a former address would be wrong at the new one. Customer ID and
     * payment interval do not depend on the address.
     */
    #[DataProvider('moves')]
    public function testDataOfFormerAddressIsNotTakenFromOrderOfSchoolOffice(callable $move): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET bus_company_customer_id = ? WHERE id = ?', [ 'K-4711', $id ]);
        $this->emptyProfile('90001');
        $move($this->findStudent('90001'));
        $this->em()->flush();
        $student = $this->findStudent('90001');
        $address = [ $student->getStreet(), $student->getHouseNumber(), $student->getPlz(), $student->getCity() ];

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame(2026, $order->getSchoolYear());
        $this->assertSame($address, [ $order->getStreet(), $order->getHouseNumber(), $order->getPlz(), $order->getCity() ]);
        $this->assertSame([ null, null, 0.0, 0.0 ], [ $order->getStop(), $order->getPublicSchool(), $order->getConfirmedDistanceToSchool(), $order->getConfirmedDistanceToPublicSchool() ]);
        $this->assertSame([ 'K-4711', 'monatlich' ], [ $order->getBusCompanyCustomerId(), $order->getPaymentInterval()?->name ]);
    }

    /**
     * The distance to the former address does not prove that the child still lives far enough away.
     */
    public function testOrderOfSchoolOfficeNeedsDistanceOfNewAddress(): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->emptyProfile('90001');
        $this->findStudent('90001')->setStreet('Ahornweg');
        $this->em()->flush();
        $this->setMinimumDistance(5.0);

        $this->continueOrder($id);

        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());
    }

    /**
     * A distance without a public school in the profile may belong to another school than the one of the previous order.
     */
    public function testPublicSchoolOfPreviousOrderKeepsItsDistance(): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->findStudent('90001')->setPublicSchool(null)->setConfirmedDistanceToPublicSchool(9.9);
        $this->em()->flush();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame([ 2026, 990002, 6.2 ], [ $order->getSchoolYear(), $order->getPublicSchool()?->getSchoolNumber(), $order->getConfirmedDistanceToPublicSchool() ]);
    }

    /**
     * The school corrects the public school in the profile, which the new order gets.
     */
    public function testCorrectedPublicSchoolAllowsContinuation(): void {
        $school = $this->findStudent('90001')->getPublicSchool()->getId();
        $this->assignPrimarySchoolAsPublicSchool('90001');
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->findStudent('90001')->setPublicSchool($this->em()->find(School::class, $school));
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertSame([ 2026, 990002 ], [ $this->findNewOrder('Erik')->getSchoolYear(), $this->findNewOrder('Erik')->getPublicSchool()?->getSchoolNumber() ]);
    }

    /**
     * The school may have entered customer ID and payment interval in the order only, and parents cannot enter them.
     */
    public function testCustomerDataOfPreviousOrderOfParentsIsKept(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->setBusCompanyCustomerId('K-4711')->getId();
        $this->findStudent('90001')->setBusCompanyCustomerId('')->setPaymentInterval(null);
        $this->em()->flush();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertSame([ 2026, 'K-4711', 'monatlich' ], [ $order->getSchoolYear(), $order->getBusCompanyCustomerId(), $order->getPaymentInterval()?->name ]);
    }

    public function testCustomerDataOfStudentTakesPrecedence(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->setBusCompanyCustomerId('K-1')->getId();
        $this->findStudent('90001')->setBusCompanyCustomerId('K-4711');
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertSame([ 2026, 'K-4711' ], [ $this->findNewOrder('Erik')->getSchoolYear(), $this->findNewOrder('Erik')->getBusCompanyCustomerId() ]);
    }

    /**
     * Parents keep the route in the profile up to date themselves, so it does not come from their previous order.
     */
    public function testOrderOfParentsIsNotCompletedFromPreviousOrder(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->findStudent('90001')->setConfirmedDistanceToPublicSchool(0);
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertSame([ 2026, 0.0 ], [ $this->findNewOrder('Erik')->getSchoolYear(), $this->findNewOrder('Erik')->getConfirmedDistanceToPublicSchool() ]);
    }

    /**
     * The school may know the public school, while only the previous order has the confirmed distance to it.
     */
    public function testDistanceToSamePublicSchoolIsTakenFromOrderOfSchoolOffice(): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->findStudent('90001')->setConfirmedDistanceToPublicSchool(0);
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertSame([ 2026, 6.2 ], [ $this->findNewOrder('Erik')->getSchoolYear(), $this->findNewOrder('Erik')->getConfirmedDistanceToPublicSchool() ]);
    }

    /**
     * A sibling whose order belongs to the school office gets a new one as well, so it counts for the ticket of a child
     * continued before, even if nobody completed its profile.
     */
    public function testSiblingWithOrderOfSchoolOfficeCounts(): void {
        $this->createOrderOfSchoolOffice('90001', '90002');
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();
        $this->emptyProfile('90001');
        $this->setMinimumDistance(5.0);

        $this->continueOrder($lena);

        $this->assertSame('2. Kind', $this->findNewOrder('Lena')->getTicket()->getName());
    }

    /**
     * The new order of a sibling may list the child, while the previous order of the child does not list the sibling.
     */
    public function testOrderOfSchoolOfficeListsSiblingOrderedBefore(): void {
        $this->createOrder('90001', '90002');
        $lena = $this->createOrderOfSchoolOffice('90002', null);

        $this->continueOrder($lena);

        $order = $this->findNewOrder('Lena');
        $this->assertSame([ 'Erik' ], array_values($order->getSiblings()->map(fn($sibling) => $sibling->getFirstname())->toArray()));
        $this->assertSame('2. Kind', $order->getTicket()->getName());
    }

    /**
     * Parents must not learn of children who are not assigned to them. A child they listed with the former school stays
     * as it is.
     */
    #[TestWith([ false ])]
    #[TestWith([ true ])]
    public function testOrderOfParentsDoesNotListUnassignedSibling(bool $isListedWithFormerSchool): void {
        $this->createOrder('90001', '90002');
        $lena = $this->createOrder('90002', null, '-1 year', 2025)->getId();

        if($isListedWithFormerSchool) {
            $this->addAsSiblingAtOtherSchool($lena, '90001');
        }

        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'eltern@example.com' ])->getAssociatedStudents()->removeElement($this->findStudent('90001'));
        $this->em()->flush();

        $this->continueOrder($lena);

        $this->assertSame(2026, $this->findNewOrder('Lena')->getSchoolYear());
        $this->assertSame($isListedWithFormerSchool ? [ null ] : [ ], array_values($this->findNewOrder('Lena')->getSiblings()->map(fn($sibling) => $sibling->getStudentAtSchool())->toArray()));
    }

    /**
     * @return iterable<string, array{callable(Student, OrderSettings): void}>
     */
    public static function unmetRequirements(): iterable {
        yield 'status' => [ function(Student $student): void { $student->setStatus('9'); } ];
        yield 'last grade' => [ function(Student $student): void { $student->setGrade('Q2'); } ];
        yield 'distance' => [ function(Student $student, OrderSettings $settings): void { $settings->minimumDistanceSekI = 7.0; } ];
        yield 'closed window' => [ function(Student $student, OrderSettings $settings): void { $settings->windowEnd = new DateTime('yesterday'); } ];
    }

    /**
     * Only the profile need not be complete. The other requirements apply to orders of the school office as well.
     */
    #[DataProvider('unmetRequirements')]
    public function testOrderOfSchoolOfficeNeedsRequirements(callable $change): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $change($this->findStudent('90001'), $settingsManager->get(OrderSettings::class));
        $this->em()->flush();
        $settingsManager->save();

        $this->continueOrder($id);

        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());
    }

    /**
     * The school corrects a public school which is no public gymnasium before the ticket is ordered again, no matter
     * whether the profile or only the previous order names it.
     */
    #[TestWith([ false ])]
    #[TestWith([ true ])]
    public function testOrderOfSchoolOfficeNeedsPublicGymnasium(bool $isProfileEmpty): void {
        $this->assignPrimarySchoolAsPublicSchool('90001');
        $id = $this->createOrderOfSchoolOffice('90001', null);

        if($isProfileEmpty) {
            $this->emptyProfile('90001');
        }

        $this->continueOrder($id);

        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());
    }

    /**
     * Employees of the school office who order for their own child complete the profile as all parents do.
     */
    public function testEmployeeNeedsCompleteProfileOfOwnChild(): void {
        $id = $this->createOrderOfSchoolOffice('90001', null);
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'admin@example.com' ])->addAssociatedBorrower($this->findStudent('90001'));
        $this->emptyProfile('90001');

        $this->continueOrder($id);

        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());
    }

    /**
     * Parents a student is no longer assigned to must not get another order, unlike the school office, to which no
     * student is assigned.
     */
    public function testOrderOfParentsNoLongerAssignedIsNotContinued(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'eltern@example.com' ])->getAssociatedStudents()->clear();
        $this->em()->flush();

        $this->continueOrder($id);

        $this->assertNull($this->em()->find(Order::class, $id)->getContinuedAt());
    }

    /**
     * An order placed through the API or in the admin area belongs to the school, even if its user has no right to orders
     * or does not exist anymore. This also holds for the next continuation.
     */
    #[TestWith([ AuditSecurityProvider::Api, 'api@example.com' ])]
    #[TestWith([ AuditSecurityProvider::Api, 'weg@example.com' ])]
    #[TestWith([ AuditSecurityProvider::Admin, 'api@example.com' ])]
    #[TestWith([ AuditSecurityProvider::Admin, 'weg@example.com' ])]
    public function testOrderPlacedBySchoolIsContinued(string $origin, string $username): void {
        $id = $this->createOrderPlacedBySchool('90001', null, $origin, $username);
        $this->emptyProfile('90001');

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertNotSame($id, $order->getId());
        $this->assertSame([ $username, $origin ], [ $order->getCreatedBy(), $order->getCreatedVia() ]);
        $this->assertSame('S1', $order->getStop()?->getExternalId());
    }

    /**
     * The sibling gets a new order as well, whichever of both is continued first.
     */
    public function testSiblingsInOrdersOfSchoolAreKeptWithoutUser(): void {
        $erik = $this->createOrderPlacedBySchool('90001', '90002', AuditSecurityProvider::Api, 'weg@example.com');
        $lena = $this->createOrderPlacedBySchool('90002', '90001', AuditSecurityProvider::Admin, 'weg@example.com');

        $this->continueOrder($erik);
        $this->continueOrder($lena);

        $this->assertSame([ '1. Kind', '2. Kind' ], [ $this->findNewOrder('Erik')->getTicket()->getName(), $this->findNewOrder('Lena')->getTicket()->getName() ]);
        $this->assertSame([ 1, 1 ], [ $this->findNewOrder('Erik')->getSiblings()->count(), $this->findNewOrder('Lena')->getSiblings()->count() ]);
    }

    /**
     * Without the account, nobody knows whether the student is still assigned to the parents.
     */
    public function testOrderOfParentsWithoutAccountIsNotContinued(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?, created_via = ? WHERE id = ?', [ 'weg@example.com', AuditSecurityProvider::Parents, $id ]);
        $this->em()->clear();

        $this->continueOrder($id);

        $this->assertSame($id, $this->findNewOrder('Erik')->getId());
    }

    /**
     * Nobody knows where orders were placed before the portal recorded it. The continuation is no place to order.
     */
    public function testUnknownOriginStaysUnknown(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_via = NULL WHERE id = ?', [ $id ]);
        $this->em()->clear();

        $this->continueOrder($id);

        $order = $this->findNewOrder('Erik');
        $this->assertNotSame($id, $order->getId());
        $this->assertNull($order->getCreatedVia());
    }

    /**
     * Nobody knows whether the school placed an older order. If its user is neither a parent of the student nor from the
     * school office, it stays as it is.
     */
    public function testOrderOfUserWithoutRightIsNotContinued(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?, created_via = NULL WHERE id = ?', [ 'api@example.com', $id ]);

        $this->continueOrder($id);

        $this->assertSame($id, $this->findNewOrder('Erik')->getId());
    }

    /**
     * The sibling gets no ticket, so it must not count for the ticket of the other child either.
     */
    public function testExcludedOrderIsNotContinued(): void {
        $erik = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET excluded_from_continuation = 1 WHERE id = ?', [ $lena ]);
        $this->em()->clear();

        $this->continueOrder($erik);
        $this->continueOrder($lena);

        $this->assertSame($lena, $this->findNewOrder('Lena')->getId());
        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
        $this->assertFalse($this->findNewOrder('Erik')->isExcludedFromContinuation());
    }

    /**
     * Without a fare level for the city there is no price, so the school first has to create one.
     */
    public function testOrderNeedsFareLevelForCity(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE student SET city = ? WHERE external_id = ?', [ 'Aachen', '90001' ]);
        $this->em()->clear();

        $this->continueOrder($id);

        $this->assertSame($id, $this->findNewOrder('Erik')->getId());
    }

    /**
     * The sibling gets no ticket, so it must not count for the ticket of the other child either.
     */
    public function testSiblingWithoutFareLevelIsRemoved(): void {
        $erik = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $this->createOrder('90002', '90001', '-1 year', 2025);
        $this->em()->getConnection()->executeStatement('UPDATE student SET city = ? WHERE external_id = ?', [ 'Aachen', '90002' ]);
        $this->em()->clear();

        $this->continueOrder($erik);

        $this->assertNotSame($erik, $this->findNewOrder('Erik')->getId());
        $this->assertCount(0, $this->findNewOrder('Erik')->getSiblings());
    }

    private function createOrderOfSchoolOffice(string $externalId, string|null $siblingExternalId): int {
        $id = $this->createOrder($externalId, $siblingExternalId, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ? WHERE id = ?', [ 'admin@example.com', $id ]);
        $this->em()->clear();

        return $id;
    }

    private function createOrderPlacedBySchool(string $externalId, string|null $siblingExternalId, string $origin, string $username): int {
        $id = $this->createOrder($externalId, $siblingExternalId, '-1 year', 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?, created_via = ? WHERE id = ?', [ $username, $origin, $id ]);
        $this->em()->clear();

        return $id;
    }

    private function setMinimumDistance(float $distance): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->minimumDistanceSekI = $distance;
        $settingsManager->save();
    }

    private function emptyProfile(string $externalId): void {
        $this->findStudent($externalId)
            ->setStop(null)
            ->setPublicSchool(null)
            ->setPaymentInterval(null)
            ->setHouseNumber('')
            ->setPlz(null)
            ->setDistanceToSchool(0)
            ->setConfirmedDistanceToSchool(0)
            ->setDistanceToPublicSchool(0)
            ->setConfirmedDistanceToPublicSchool(0);
        $this->em()->flush();
        $this->em()->clear();
    }

    /**
     * @param string[] $excludeGrades
     */
    private function continueOrder(int $id, array $excludeGrades = [ ]): void {
        self::getContainer()->get(ContinueOrderMessageHandler::class)(new ContinueOrderMessage($id, $excludeGrades, 2026));
        $this->em()->clear();
    }

    private function findNewOrder(string $firstname): Order {
        return $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => $firstname ], [ 'id' => 'DESC' ]);
    }

    private function removeOrder(Order $order): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/remove', $order->getUuid()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="confirm"]')->form();
        $form['confirm[group_general][confirm]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/orders');
        $this->em()->clear();
    }
}
