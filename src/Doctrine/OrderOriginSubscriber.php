<?php

namespace App\Doctrine;

use App\Audit\AuditSecurityProvider;
use App\Entity\Order;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * An order of the API belongs to the school, whoever the token belongs to. The order keeps where it was placed, as the
 * audit log may be disabled or cleaned up.
 */
#[AsDoctrineListener(event: Events::prePersist)]
readonly class OrderOriginSubscriber {

    public function __construct(
        private AuditSecurityProvider $originProvider
    ) { }

    public function prePersist(PrePersistEventArgs $eventArgs): void {
        $order = $eventArgs->getObject();

        // A continued order keeps the origin of the previous one, as it keeps its author.
        if($order instanceof Order && !$order->hasTakenOrigin()) {
            $order->setCreatedVia($this->originProvider->getOrigin());
        }
    }
}
