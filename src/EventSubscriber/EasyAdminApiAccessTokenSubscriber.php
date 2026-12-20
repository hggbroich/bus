<?php

namespace App\EventSubscriber;

use App\Entity\ApiAccessToken;
use App\Utils\SecurityUtils;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntityPersistedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityPersistedEvent;
use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

readonly class EasyAdminApiAccessTokenSubscriber implements EventSubscriberInterface {

    public function __construct(
        private SecurityUtils $securityUtils,
        private RequestStack $requestStack
    ) {

    }

    public function onBeforeEntityPersisted(BeforeEntityPersistedEvent $event): void {
        $entity = $event->getEntityInstance();

        if(!$entity instanceof ApiAccessToken) {
            return;
        }

        $entity->setAccessToken($this->securityUtils->createRandomString(64));
    }

    /**
     * The portal stores only the hash of the token, so it is shown this one time only.
     */
    public function onAfterEntityPersisted(AfterEntityPersistedEvent $event): void {
        $entity = $event->getEntityInstance();
        $session = $this->requestStack->getSession();

        if(!$entity instanceof ApiAccessToken || $entity->getAccessToken() === null || !$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        $session->getFlashBag()->add('warning', sprintf('Neues Token: %s – Bitte jetzt kopieren. Das Portal zeigt es nur dieses eine Mal.', $entity->getAccessToken()));
    }

    #[Override]
    public static function getSubscribedEvents(): array {
        return [
            BeforeEntityPersistedEvent::class => 'onBeforeEntityPersisted',
            AfterEntityPersistedEvent::class => 'onAfterEntityPersisted',
        ];
    }
}
