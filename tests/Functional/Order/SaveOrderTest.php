<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use App\Ticket\AssignmentStrategy\BirthdayAndAgeAssignmentStrategy;
use DateTime;
use Exception;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class SaveOrderTest extends FunctionalTestCase {

    public function testIbanIsStoredEncrypted(): void {
        $row = $this->fetchOrderRow($this->createOrder()->getId());

        $this->assertSame(self::IBAN_PREVIEW, $row['iban']);
        $this->assertStringNotContainsString(self::IBAN, implode('|', $row));
        $this->assertSame(self::IBAN, $this->decrypt($row['encrypted_iban']));
    }

    public function testUnchangedIbanIsNotEncryptedAgain(): void {
        $id = $this->createOrder()->getId();
        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];

        $order = $this->reload($id);
        $order->setDepositorFirstname('Erwin');
        $order->setIban($order->getIban());
        $this->em()->flush();

        $row = $this->fetchOrderRow($id);
        $this->assertSame('Erwin', $row['depositor_firstname']);
        $this->assertSame(self::IBAN_PREVIEW, $row['iban']);
        $this->assertSame($encryptedIban, $row['encrypted_iban']);
    }

    public function testChangedIbanIsEncrypted(): void {
        $id = $this->createOrder()->getId();

        $this->reload($id)->setIban(self::OTHER_IBAN);
        $this->em()->flush();

        $row = $this->fetchOrderRow($id);
        $this->assertSame(self::OTHER_IBAN_PREVIEW, $row['iban']);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($row['encrypted_iban']));
    }

    public function testTicketDependsOnOlderSiblings(): void {
        $this->assertSame('1. Kind', $this->createOrder('90001', '90002')->getTicket()->getName());
        $lena = $this->createOrder('90002', '90001');
        $this->assertSame('2. Kind', $lena->getTicket()->getName());

        $this->em()->remove($lena);
        $this->em()->flush();
        $this->assertSame('1. Kind', $this->createOrder('90002', null)->getTicket()->getName());
    }

    /**
     * The ordering child counts with the birthday of the order, not with that of its profile.
     */
    public function testTicketDependsOnBirthdayOfOrder(): void {
        $id = $this->createOrder('90001', '90002')->getId();

        $this->reload($id)->setBirthday(new DateTime('2015-01-01'));
        $this->em()->flush();

        $this->assertSame('2. Kind', $this->reload($id)->getTicket()->getName());
        $this->assertSame('2012-03-04', $this->findStudent('90001')->getBirthday()->format('Y-m-d'));
    }

    /**
     * Siblings born on the same day are ordered by their first name, so a new first name of the order assigns the ticket
     * again.
     */
    public function testTicketDependsOnFirstnameOfOrderForSameBirthday(): void {
        $id = $this->createOrder('90001', '90002')->getId();

        $this->reload($id)->setBirthday(new DateTime('2014-07-08'))->setFirstname('Anton');
        $this->em()->flush();
        $this->assertSame('1. Kind', $this->reload($id)->getTicket()->getName());

        $this->reload($id)->setFirstname('Zora');
        $this->em()->flush();
        $this->assertSame('2. Kind', $this->reload($id)->getTicket()->getName());
    }

    /**
     * The strategy without adult children orders the remaining children by the data of the order, too.
     */
    public function testTicketWithoutAdultChildrenDependsOnBirthdayOfOrder(): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->assignmentStrategy = BirthdayAndAgeAssignmentStrategy::class;
        $settingsManager->save();
        $id = $this->createOrder('90002', '90001')->getId();
        $this->assertSame('2. Kind', $this->reload($id)->getTicket()->getName());

        $this->reload($id)->setBirthday(new DateTime('2010-01-01'));
        $this->em()->flush();

        $this->assertSame('1. Kind', $this->reload($id)->getTicket()->getName());
    }

    public function testFareLevelDependsOnCity(): void {
        $id = $this->createOrder()->getId();
        $this->assertSame('Würselen', $this->reload($id)->getFareLevel()->getCity());

        $this->reload($id)->setCity('Alsdorf');
        $this->em()->flush();
        $this->assertSame('Alsdorf', $this->reload($id)->getFareLevel()->getCity());
    }

    public function testCityWithoutFareLevelIsRejected(): void {
        $id = $this->createOrder()->getId();
        $this->reload($id)->setCity('Unbekannt');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Preisstufe für Ort "Unbekannt" nicht vorhanden.');
        $this->em()->flush();
    }

    public function testRemovedSiblingIsDeleted(): void {
        $id = $this->createOrder()->getId();

        $order = $this->reload($id);
        $order->removeSibling($order->getSiblings()->first());
        $this->em()->flush();

        $this->assertCount(0, $this->reload($id)->getSiblings());
    }

    public function testOtherOrdersKeepTicketAndFareLevel(): void {
        $id = $this->createOrder(createdAt: '-1 year')->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        $this->reload($id);
        $this->createOrder('90002', '90001');

        $this->assertSame($row, $this->fetchOrderRow($id));
    }

    public function testTicketIsAssignedAgainIfSiblingIsRemoved(): void {
        $id = $this->createOrder('90002', '90001')->getId();
        $this->assertSame('2. Kind', $this->reload($id)->getTicket()->getName());

        $order = $this->reload($id);
        $order->removeSibling($order->getSiblings()->first());
        $this->em()->flush();

        $this->assertSame('1. Kind', $this->reload($id)->getTicket()->getName());
    }

    /**
     * @return iterable<string, array{callable(Order): void}>
     */
    public static function changesWithoutEffectOnTicket(): iterable {
        yield 'depositor' => [ fn(Order $order) => $order->setDepositorFirstname('Erwin') ];
        yield 'IBAN' => [ fn(Order $order) => $order->setIban(self::OTHER_IBAN) ];
        yield 'customer ID' => [ fn(Order $order) => $order->setBusCompanyCustomerId('K-4711') ];
    }

    /**
     * Ticket and fare level stay as ordered, unless data they depend on changes. Otherwise changed settings, such as the
     * effective date of the next school year, would change running orders.
     */
    #[DataProvider('changesWithoutEffectOnTicket')]
    public function testTicketAndFareLevelAreKeptIfOtherDataChanges(callable $change): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        $change($this->reload($id));
        $this->em()->flush();

        $changedRow = $this->fetchOrderRow($id);
        $this->assertSame($row['ticket_id'], $changedRow['ticket_id']);
        $this->assertSame($row['fare_level_id'], $changedRow['fare_level_id']);
    }

    public function testTicketAndFareLevelAreAssignedAgainIfCityChanges(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);

        $this->reload($id)->setCity('Alsdorf');
        $this->em()->flush();

        $order = $this->reload($id);
        $this->assertSame('1. Kind', $order->getTicket()->getName());
        $this->assertSame('Alsdorf', $order->getFareLevel()->getCity());
    }

    private function reload(int $id): Order {
        $this->em()->clear();
        return $this->em()->find(Order::class, $id);
    }
}
