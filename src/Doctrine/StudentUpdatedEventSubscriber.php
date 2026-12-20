<?php

namespace App\Doctrine;

use App\Audit\AuditSecurityProvider;
use App\Entity\Student;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[AsDoctrineListener(event: Events::onFlush)]
readonly class StudentUpdatedEventSubscriber {

    // A confirmed distance belongs to the public school it was measured to.
    private const array ResetMap = [
        'publicSchool' => 'confirmedDistanceToPublicSchool',
        'distanceToPublicSchool' => 'confirmedDistanceToPublicSchool',
        'distanceToSchool' => 'confirmedDistanceToSchool',
    ];

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AuditSecurityProvider $originProvider
    ) { }

    public function onFlush(OnFlushEventArgs $eventArgs): void {
        // Distances entered by the school, in the admin area or through the API, are confirmed already, only those of
        // parents need to be checked again
        if($this->authorizationChecker->isGranted('ROLE_STUDENT_ADMIN') || $this->originProvider->getOrigin() === AuditSecurityProvider::Api) {
            return;
        }

        $uow = $eventArgs->getObjectManager()->getUnitOfWork();

        foreach($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Student) {
                $changeset = $uow->getEntityChangeSet($entity);
                $propertyAccessor = PropertyAccess::createPropertyAccessor();

                foreach($changeset as $field => $values) {
                    if(!isset(self::ResetMap[$field])) {
                        continue;
                    }

                    $resetField = self::ResetMap[$field];
                    $propertyAccessor->setValue($entity, $resetField, 0);
                }

                $uow->recomputeSingleEntityChangeSet($eventArgs->getObjectManager()->getClassMetadata(get_class($entity)), $entity);
            }
        }
    }
}
