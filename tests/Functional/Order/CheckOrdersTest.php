<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Entity\ProcessedMessage;
use App\Entity\School;
use App\Entity\StudentSibling;
use App\Order\Check\OrderChecker;
use App\Order\Check\Violation;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

class CheckOrdersTest extends FunctionalTestCase {

    public function testOrdersAreCheckedByWorker(): void {
        $id = $this->createOrder('90001', '90002')->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->checkWindowStart = new DateTime('-1 day');
        $orderSettings->checkWindowEnd = new DateTime('+1 day');
        $settingsManager->save();

        $this->runConsoleCommand('app:orders:check');
        $this->assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));

        $this->runConsoleCommand('messenger:consume', [ 'receivers' => [ 'async' ], '--limit' => 1, '--time-limit' => 10 ]);
        $this->assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
        $this->assertSame(1, $this->em()->getRepository(ProcessedMessage::class)->count());

        $this->em()->clear();
        $order = $this->em()->find(Order::class, $id);
        $this->assertNotNull($order->getLastCheckedAt());
        $this->assertTrue($order->isIncorrect(), 'There is no order for the sibling.');
        $this->assertSame(self::IBAN, $this->decrypt($order->getEncryptedIban()));

        $this->assertOnlyCheckResultChanged($row, $id);
    }

    public function testOrdersAreNotCheckedWithoutEndOfCheckWindow(): void {
        $this->createOrder();

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->checkWindowStart = new DateTime('-1 day');
        $orderSettings->checkWindowEnd = null;
        $settingsManager->save();

        $this->runConsoleCommand('app:orders:check');
        $this->assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    /**
     * Without a check there is no new result, so an incorrect order stays incorrect.
     */
    public function testResultStaysWhenCheckWindowChangesBeforeCheck(): void {
        $this->setCheckWindow();
        $id = $this->createIncorrectOrder();
        $row = $this->fetchOrderRow($id);
        $this->runConsoleCommand('app:orders:check');
        $this->moveCheckWindow();

        $this->runConsoleCommand('messenger:consume', [ 'receivers' => [ 'async' ], '--limit' => 1, '--time-limit' => 10 ]);

        $this->assertSame(1, $this->em()->getRepository(ProcessedMessage::class)->count());
        $this->assertSame($row, $this->fetchOrderRow($id));
    }

    /**
     * The page checks the order as well. It tells how to get a new result, as the order stays out of the export.
     */
    #[TestWith([ '/admin/order/%d' ])]
    #[TestWith([ '/admin/order/%d/edit' ])]
    public function testResultStaysWhenOrderIsShownOutsideCheckWindow(string $page): void {
        $id = $this->createIncorrectOrder();
        $row = $this->fetchOrderRow($id);
        $this->moveCheckWindow();
        $this->login('admin@example.com');

        $this->client->request('GET', sprintf($page, $id));

        self::assertSelectorTextContains('.alert-warning', 'Zeitfenster in den Einstellungen erweitern');
        $this->assertSame($row, $this->fetchOrderRow($id));
    }

    /**
     * @return iterable<string, array{string, string|null, bool}>
     */
    public static function foreignSiblingsOfOtherOrder(): iterable {
        yield 'same' => [ '2010-05-06', '990002', false ];
        yield 'other birthday' => [ '2010-05-07', '990002', true ];
        yield 'other school' => [ '2010-05-06', null, true ];
    }

    /**
     * Siblings at other schools must be listed the same way in the orders of all siblings at the school, as the ticket
     * depends on them.
     */
    #[DataProvider('foreignSiblingsOfOtherOrder')]
    public function testForeignSiblingsMustBeTheSame(string $birthday, string|null $schoolNumber, bool $isReported): void {
        $this->setCheckWindow();
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001')->getId();
        $this->addForeignSibling($erik, '2010-05-06', '990002');
        $this->addForeignSibling($lena, $birthday, $schoolNumber);

        $violations = self::getContainer()->get(OrderChecker::class)->check($this->em()->find(Order::class, $erik), markOrdersIncorrect: false)->violations;

        $messages = array_map(fn(Violation $violation) => $violation->messageKey, $violations);
        $this->assertSame($isReported, in_array('orders.checks.foreign_siblings.message', $messages));
    }

    /**
     * Each sibling at the school needs an order for the same school year, as only siblings with a ticket count.
     */
    public function testOrderOfSiblingForOtherSchoolYearIsReportedAsMissing(): void {
        $this->setCheckWindow();
        $erik = $this->createOrder('90001', '90002')->getId();
        $this->createOrder('90002', '90001', schoolYear: 2025);

        $violations = self::getContainer()->get(OrderChecker::class)->check($this->em()->find(Order::class, $erik), markOrdersIncorrect: false)->violations;

        $this->assertContains('orders.checks.siblings_incomplete.message', array_map(fn(Violation $violation) => $violation->messageKey, $violations));
    }

    /**
     * Only the order of a sibling for the same school year is compared, as the other one may list other siblings.
     */
    public function testOrderOfSiblingForOtherSchoolYearIsNotCompared(): void {
        $this->setCheckWindow();
        $erik = $this->createOrder('90001', '90002')->getId();
        $this->createOrder('90002', null, schoolYear: 2025);
        $this->addForeignSibling($erik, '2010-05-06', '990002');

        $violations = self::getContainer()->get(OrderChecker::class)->check($this->em()->find(Order::class, $erik), markOrdersIncorrect: false)->violations;

        $messages = array_map(fn(Violation $violation) => $violation->messageKey, $violations);
        $this->assertNotContains('orders.checks.foreign_siblings.message', $messages);
        $this->assertNotContains('orders.checks.self_included.message', $messages);
    }

    public function testOtherSchoolThanPublicGymnasiumIsReported(): void {
        $this->setCheckWindow();
        $id = $this->createOrder()->getId();
        $order = $this->em()->find(Order::class, $id);
        $order->setPublicSchool($this->assignPrimarySchoolAsPublicSchool('90001'));
        $this->em()->flush();

        $violations = self::getContainer()->get(OrderChecker::class)->check($order, markOrdersIncorrect: false)->violations;

        $this->assertContains('orders.checks.public_school_no_gymnasium.message', array_map(fn(Violation $violation) => $violation->messageKey, $violations));
    }

    public function testOrderInCheckWindowHasNoHint(): void {
        $this->setCheckWindow();
        $id = $this->createIncorrectOrder();
        $this->login('admin@example.com');

        $this->client->request('GET', sprintf('/admin/order/%d', $id));

        self::assertSelectorTextNotContains('body', 'Zeitfenster in den Einstellungen erweitern');
    }

    private function createIncorrectOrder(): int {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET is_incorrect = 1, last_checked_at = ? WHERE id = ?', [ '2026-01-02 03:04:05', $id ]);
        $this->em()->clear();

        return $id;
    }

    private function moveCheckWindow(): void {
        $this->setCheckWindow('+1 month', '+2 months');
    }

    private function addForeignSibling(int $id, string $birthday, string|null $schoolNumber): void {
        $this->em()->find(Order::class, $id)->addSibling(
            new StudentSibling()
                ->setFirstname('Paul')
                ->setLastname('Mustermann')
                ->setBirthday(new DateTime($birthday))
                ->setSchool($schoolNumber === null ? null : $this->em()->getRepository(School::class)->findOneBy([ 'schoolNumber' => (int)$schoolNumber ]))
        );
        $this->em()->flush();
        $this->em()->clear();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runConsoleCommand(string $name, array $input = [ ]): void {
        $tester = new CommandTester(new Application(self::$kernel)->find($name));
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();
    }
}
