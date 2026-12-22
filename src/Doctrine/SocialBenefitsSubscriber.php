<?php

namespace App\Doctrine;

use App\Entity\Order;
use App\Entity\Student;
use App\Order\CurrentSchoolYear;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * The school records social benefits for the student, often only after the parents have ordered. The orders of the
 * current and later school years follow, while earlier ones keep what applied then. An order also follows if the school
 * corrects its school year to such a year. This runs before the listeners which record the time and the author of a
 * change, so they notice the changed orders.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 10)]
readonly class SocialBenefitsSubscriber {

    public function __construct(
        private CurrentSchoolYear $currentSchoolYear
    ) { }

    public function onFlush(OnFlushEventArgs $eventArgs): void {
        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach($uow->getScheduledEntityUpdates() as $entity) {
            $orders = match(true) {
                $entity instanceof Student && isset($uow->getEntityChangeSet($entity)['sgb12']) => $entity->getOrders(),
                $entity instanceof Order && isset($uow->getEntityChangeSet($entity)['schoolYear']) => [ $entity ],
                default => [ ]
            };

            foreach($orders as $order) {
                if($order->getSchoolYear() < $this->currentSchoolYear->get() || $uow->isScheduledForDelete($order)) {
                    continue;
                }

                $order->setSgb12($order->getStudent()->isSgb12());
                $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Order::class), $order);
            }
        }
    }
}
