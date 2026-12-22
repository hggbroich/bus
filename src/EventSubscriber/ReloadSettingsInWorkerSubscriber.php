<?php

namespace App\EventSubscriber;

use App\Settings\OrderSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * A worker runs for a long time and its services keep the settings they were created with. Without reloading them, it
 * would continue and check orders with the window of the previous school year.
 */
readonly class ReloadSettingsInWorkerSubscriber implements EventSubscriberInterface {

    public function __construct(
        private SettingsManagerInterface $settingsManager,
        private OrderSettings $orderSettings
    ) { }

    public function onWorkerMessageReceived(): void {
        $this->settingsManager->reload($this->orderSettings);
    }

    #[Override]
    public static function getSubscribedEvents(): array {
        return [
            WorkerMessageReceivedEvent::class => 'onWorkerMessageReceived'
        ];
    }
}
