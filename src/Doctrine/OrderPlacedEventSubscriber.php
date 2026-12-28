<?php

namespace App\Doctrine;

use App\Audit\AuditSecurityProvider;
use App\Entity\Order;
use App\Entity\StudentSibling;
use App\FareLevel\FareLevelSetter;
use App\Settings\OrderSettings;
use App\Ticket\TicketManager;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;

/**
 * Ticket and fare level stay as ordered. They are assigned again only if data they depend on changes. For the ticket
 * these are the student, the first name, the birthday, the city, the siblings and the school year. The first name
 * orders siblings born on the same day. The fare level depends on the student, the city and the school year only.
 * Otherwise changed settings, such as the effective date of the next school year, would change running orders, for
 * example when only the account of an order changes. The settings belong to the school year parents order for, so
 * orders of other school years are never assigned anew. The school chooses their ticket and fare level, and it sets
 * them itself when it changes an order through the API.
 */
#[AsDoctrineListener(event: Events::onFlush)]
readonly class OrderPlacedEventSubscriber {

    private const array TicketAndFareLevelFields = [ 'student', 'firstname', 'birthday', 'city', 'schoolYear' ];

    private const array FareLevelFields = [ 'student', 'city', 'schoolYear' ];

    public function __construct(
        private TicketManager $ticketManager,
        private FareLevelSetter $fareLevelSetter,
        private OrderSettings $orderSettings,
        private AuditSecurityProvider $originProvider
    ) {

    }

    public function onFlush(OnFlushEventArgs $eventArgs): void {
        if($this->originProvider->getOrigin() === AuditSecurityProvider::Api) {
            return;
        }

        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach($this->getChangedOrders($uow) as $order) {
            $this->ticketManager->assignTicket($order);

            // A change of the siblings thus keeps a fare level the school has chosen.
            if($this->needsNewFareLevel($uow, $order)) {
                $this->fareLevelSetter->setFareLevel($order);
            }

            $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Order::class), $order);
        }
    }

    /**
     * @return Order[]
     */
    private function getChangedOrders(UnitOfWork $uow): array {
        $orders = [ ];

        foreach([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            $order = match(true) {
                $entity instanceof Order && $this->needsNewTicketAndFareLevel($uow, $entity) => $entity,
                $entity instanceof StudentSibling => $entity->getOrder(),
                default => null
            };

            if($order !== null && !$uow->isScheduledForDelete($order) && $order->getSchoolYear() === $this->orderSettings->schoolYear) {
                $orders[spl_object_id($order)] = $order;
            }
        }

        return array_values($orders);
    }

    private function needsNewTicketAndFareLevel(UnitOfWork $uow, Order $order): bool {
        return $uow->isScheduledForInsert($order)
            || count(array_intersect(self::TicketAndFareLevelFields, array_keys($uow->getEntityChangeSet($order)))) > 0;
    }

    private function needsNewFareLevel(UnitOfWork $uow, Order $order): bool {
        return $uow->isScheduledForInsert($order)
            || count(array_intersect(self::FareLevelFields, array_keys($uow->getEntityChangeSet($order)))) > 0;
    }
}
