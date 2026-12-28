<?php

namespace App\Doctrine;

use App\Entity\Order;
use App\Entity\Student;
use App\Order\CurrentSchoolYear;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * The bus company assigns customer ID and payment interval, often only after the parents have ordered. If the school
 * exports the order again, it must contain them, so orders of the current and later school years which lack them get
 * them from the student. A value the order has already stays, as the portal cannot tell which one is right. This runs
 * before the listeners which record the time and the author of a change, so they notice the changed orders.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 10)]
readonly class CustomerDataSubscriber {

    public function __construct(
        private CurrentSchoolYear $currentSchoolYear
    ) { }

    public function onFlush(OnFlushEventArgs $eventArgs): void {
        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach($uow->getScheduledEntityUpdates() as $entity) {
            $changeSet = $uow->getEntityChangeSet($entity);
            $orders = match(true) {
                $entity instanceof Student && (isset($changeSet['busCompanyCustomerId']) || isset($changeSet['paymentInterval'])) => $entity->getOrders(),
                $entity instanceof Order && isset($changeSet['schoolYear']) => [ $entity ],
                default => [ ]
            };

            foreach($orders as $order) {
                if($order->getSchoolYear() < $this->currentSchoolYear->get() || $uow->isScheduledForDelete($order)) {
                    continue;
                }

                $order->setBusCompanyCustomerId($order->getBusCompanyCustomerId() ?: $order->getStudent()->getBusCompanyCustomerId());
                $order->setPaymentInterval($order->getPaymentInterval() ?? $order->getStudent()->getPaymentInterval());
                $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Order::class), $order);
            }
        }
    }
}
