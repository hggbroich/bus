<?php

namespace App\Tests\Functional\Doctrine;

use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Events;
use RuntimeException;

/**
 * Whoever saves learns why it failed, and nothing of a failed change is saved.
 */
class LockingTransactionTest extends FunctionalTestCase {

    public function testChangeIsSaved(): void {
        $order = $this->createOrder();

        $result = $this->change($order, fn() => $this->em()->flush());

        $this->assertSame($order, $result);
        $this->assertSame('Alsdorf', $this->fetchOrderRow($order->getId())['depositor_city']);
    }

    public function testChangeIsNotSavedWithoutFlush(): void {
        $order = $this->createOrder();

        $this->change($order, fn() => null);

        $this->assertSame('Würselen', $this->fetchOrderRow($order->getId())['depositor_city']);
    }

    /**
     * The database drops the transaction with all savepoints before it reports the deadlock.
     */
    public function testDeadlockIsReported(): void {
        $order = $this->createOrder();
        $this->em()->getEventManager()->addEventListener(Events::preUpdate, $this->createDeadlockListener());

        try {
            $this->change($order, fn() => $this->em()->flush());
            $this->fail('The deadlock was not reported.');
        } catch(DeadlockException) { }

        $this->assertFalse($this->em()->getConnection()->isTransactionActive());
        $this->assertSame('Würselen', $this->fetchOrderRow($order->getId())['depositor_city']);
    }

    public function testOtherErrorIsReported(): void {
        $order = $this->createOrder();
        $error = new RuntimeException();

        try {
            $this->change($order, function() use($error): void {
                $this->em()->flush();

                throw $error;
            });
            $this->fail('The error was not reported.');
        } catch(RuntimeException $e) {
            $this->assertSame($error, $e);
        }

        $this->assertFalse($this->em()->getConnection()->isTransactionActive());
        $this->assertFalse($this->em()->isOpen());
        $this->assertSame('Würselen', $this->fetchOrderRow($order->getId())['depositor_city']);
    }

    private function change(Order $order, callable $save): Order {
        return self::getContainer()->get(LockingTransaction::class)->run(function() use($order, $save): Order {
            $order->setDepositorCity('Alsdorf');
            $save();

            return $order;
        });
    }
}
