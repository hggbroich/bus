<?php

namespace App\Doctrine;

use App\Entity\Order;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\ClockInterface;

/**
 * Whoever deletes an order, parents in the portal or the school office for them, wants none from the continuation
 * either. The continuation therefore is done with the order of the previous school year, even if it skipped the child
 * so far. This is no change of that order, so a query keeps the time and the author of its last change.
 */
#[AsDoctrineListener(event: Events::postRemove)]
readonly class OrderRemovedEventSubscriber {

    public function __construct(
        private ClockInterface $clock
    ) { }

    public function postRemove(PostRemoveEventArgs $eventArgs): void {
        $order = $eventArgs->getObject();

        if(!$order instanceof Order || $order->getStudent() === null || $order->getSchoolYear() === null) {
            return;
        }

        $eventArgs->getObjectManager()->createQueryBuilder()
            ->update(Order::class, 'o')
            ->set('o.continuedAt', ':continuedAt')
            ->where('o.student = :student')
            ->andWhere('o.schoolYear = :schoolYear')
            ->andWhere('o.continuedAt IS NULL')
            ->setParameter('continuedAt', DateTime::createFromImmutable($this->clock->now()))
            ->setParameter('student', $order->getStudent()->getId())
            ->setParameter('schoolYear', $order->getSchoolYear() - 1)
            ->getQuery()
            ->execute();
    }
}
