<?php

namespace App\Order\Continuation;

use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use Symfony\Component\Messenger\MessageBusInterface;

readonly class ContinueOrderManager {
    public function __construct(
        private MessageBusInterface $messageBus,
        private OrderRepositoryInterface $orderRepository
    ) {

    }

    /**
     * Late orders of a school year may be placed while the window for the next one is open, so the school year of the
     * orders decides which ones are continued, not the date they were placed.
     */
    public function continueOrders(ContinueOrdersRequest $request): int {
        $orders = $this->orderRepository->findAllInSchoolYear($request->schoolYear - 1);

        if($request->orderIds !== null) {
            $orders = array_filter($orders, fn(Order $order): bool => in_array($order->getId(), $request->orderIds, true));
        }

        foreach($orders as $order) {
            $message = new ContinueOrderMessage($order->getId(), $request->excludeGrades, $request->schoolYear);
            $this->messageBus->dispatch($message);
        }

        return count($orders);
    }
}
