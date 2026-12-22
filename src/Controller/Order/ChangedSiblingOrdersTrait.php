<?php

namespace App\Controller\Order;

use App\Entity\Order;
use Symfony\Component\Translation\TranslatableMessage;

trait ChangedSiblingOrdersTrait {

    /**
     * Parents change these orders without opening them, and the tickets may change as well.
     *
     * @param Order[] $changedOrders
     */
    private function addFlashForChangedSiblingOrders(array $changedOrders): void {
        foreach($changedOrders as $order) {
            $this->addFlash('info', new TranslatableMessage('orders.siblings.order_changed', [
                '%firstname%' => $order->getFirstname()
            ]));
        }
    }
}
