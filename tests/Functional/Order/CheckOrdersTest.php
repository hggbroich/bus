<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Entity\ProcessedMessage;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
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
     * @param array<string, mixed> $input
     */
    private function runConsoleCommand(string $name, array $input = [ ]): void {
        $tester = new CommandTester(new Application(self::$kernel)->find($name));
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();
    }
}
