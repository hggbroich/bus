<?php

namespace App\Doctrine;

use App\Audit\AuditSecurityProvider;
use App\Entity\Order;
use DateTime;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The school tells its own changes of an account from those of the parents by the last change of the account. It is
 * kept with the order, as the audit log may be disabled or cleaned up. Only the account holder and the IBAN count. An
 * IBAN entered again counts as well, as the portal cannot decrypt the IBAN to compare it.
 */
#[AsDoctrineListener(event: Events::onFlush)]
readonly class AccountChangeSubscriber {

    private const array AccountFields = [
        'depositorFirstname', 'depositorLastname', 'depositorBirthday', 'depositorStreet', 'depositorHouseNumber',
        'depositorPlz', 'depositorCity', 'depositorCountry', 'depositorPhoneNumber', 'depositorEmail', 'iban',
        'encryptedIban'
    ];

    public function __construct(
        private AuditSecurityProvider $originProvider,
        private Security $security,
        private ClockInterface $clock
    ) { }

    public function onFlush(OnFlushEventArgs $eventArgs): void {
        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if(!$entity instanceof Order) {
                continue;
            }

            // A continued order keeps the last change of the account of the previous order, even if it is unknown.
            $hasAccountChanged = $uow->isScheduledForInsert($entity)
                ? !$entity->hasTakenAccountChange()
                : $this->hasAccountChanged($uow->getEntityChangeSet($entity));

            if($hasAccountChanged) {
                $entity->setAccountChangedAt(DateTime::createFromImmutable($this->clock->now()));
                $entity->setAccountChangedVia($this->originProvider->getOrigin());
                $entity->setAccountChangedBy($this->security->getUser()?->getUserIdentifier());
                $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Order::class), $entity);
            }
        }
    }

    private function hasAccountChanged(array $changeSet): bool {
        foreach(self::AccountFields as $field) {
            if(array_key_exists($field, $changeSet) && !$this->isSame($changeSet[$field][0], $changeSet[$field][1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dates are compared by value, as a form may set an equal date as a new object.
     */
    private function isSame(mixed $old, mixed $new): bool {
        if($old instanceof DateTimeInterface && $new instanceof DateTimeInterface) {
            return $old->format('Y-m-d') === $new->format('Y-m-d');
        }

        return $old === $new;
    }
}
