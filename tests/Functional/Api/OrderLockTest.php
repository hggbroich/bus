<?php

namespace App\Tests\Functional\Api;

use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

/**
 * While the API compares the checksum and saves, nobody else changes the order or its siblings or adds a sibling, and
 * the comparison uses the data as stored, not as loaded before.
 */
class OrderLockTest extends FunctionalTestCase {

    private Connection $other;

    protected function setUp(): void {
        parent::setUp();

        $this->other = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void {
        $this->other->close();

        if($this->em()->getConnection()->isTransactionActive()) {
            $this->em()->rollback();
        }

        parent::tearDown();
    }

    public function testOrderCannotBeChanged(): void {
        $id = $this->createOrder()->getId();
        $this->lock($id);

        $this->expectException(LockWaitTimeoutException::class);
        $this->other->executeStatement('UPDATE `order` SET depositor_city = ? WHERE id = ?', [ 'Alsdorf', $id ]);
    }

    public function testSiblingCannotBeChanged(): void {
        $id = $this->createOrder()->getId();
        $this->lock($id);

        $this->expectException(LockWaitTimeoutException::class);
        $this->other->executeStatement('UPDATE student_sibling SET firstname = ? WHERE order_id = ?', [ 'Lea', $id ]);
    }

    public function testSiblingCannotBeAdded(): void {
        $id = $this->createOrder(siblingExternalId: null)->getId();
        $this->lock($id);

        $this->expectException(LockWaitTimeoutException::class);
        $this->other->executeStatement('INSERT INTO student_sibling (order_id, firstname, lastname, birthday) VALUES (?, ?, ?, ?)', [ $id, 'Lea', 'Mustermann', '2015-01-01' ]);
    }

    public function testOrderIsReloaded(): void {
        $order = $this->createOrder();
        $this->other->executeStatement('UPDATE `order` SET depositor_city = ? WHERE id = ?', [ 'Alsdorf', $order->getId() ]);
        $this->other->executeStatement('UPDATE student_sibling SET firstname = ? WHERE order_id = ?', [ 'Lea', $order->getId() ]);

        $locked = $this->lock($order->getId());

        $this->assertSame($order, $locked);
        $this->assertSame('Alsdorf', $locked->getDepositorCity());
        $this->assertSame('Lea', $locked->getSiblings()->first()->getFirstname());
    }

    private function lock(int $id): Order {
        $this->em()->beginTransaction();
        $order = self::getContainer()->get(OrderRepositoryInterface::class)->findOneByIdForUpdate($id);
        $this->assertNotNull($order);

        return $order;
    }
}
