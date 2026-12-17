<?php

namespace App\Tests\Functional\Order;

use App\Entity\Order;
use App\Tests\Functional\FunctionalTestCase;
use Exception;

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
        $this->assertSame('2. Kind', $this->createOrder('90002', '90001')->getTicket()->getName());
        $this->assertSame('1. Kind', $this->createOrder('90002', null)->getTicket()->getName());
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

    private function reload(int $id): Order {
        $this->em()->clear();
        return $this->em()->find(Order::class, $id);
    }
}
