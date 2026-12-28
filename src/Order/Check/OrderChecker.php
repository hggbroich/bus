<?php

namespace App\Order\Check;

use App\Entity\Order;
use App\Repository\OrderRepositoryInterface;
use App\Settings\OrderSettings;
use SchulIT\CommonBundle\Helper\DateHelper;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

readonly class OrderChecker {

    /**
     * @param CheckInterface[] $checks
     */
    public function __construct(
        #[AutowireIterator(CheckInterface::AUTOCONFIGURE_TAG)] private iterable $checks,
        private OrderRepositoryInterface $orderRepository,
        private OrderSettings $orderSettings,
        private DateHelper $dateHelper,
        private MessageBusInterface $messageBus
    ) {
    }

    /**
     * The result is stored only inside the check window. An order waiting for its check may be outside once the school
     * changes the window, and an order found incorrect would then count as correct and be exported.
     */
    public function check(Order $order, bool $markOrdersIncorrect = true): ViolationList {
        $violations = [];

        foreach ($this->checks as $check) {
            $violations = array_merge(
                $violations,
                $check->check($order)
            );
        }

        if($markOrdersIncorrect === true && $this->isInCheckWindow($order)) {
            $this->orderRepository->updateCheckResult($order, count($violations) > 0, $this->dateHelper->getNow());
        }

        return new ViolationList(
            $order->getId(),
            $violations
        );
    }

    /**
     * The checks find nothing wrong with an order placed at another time, which does not mean that it is correct.
     */
    public function isInCheckWindow(Order $order): bool {
        return $this->orderSettings->checkWindowStart !== null
            && $this->orderSettings->checkWindowEnd !== null
            && $this->dateHelper->isBetween($order->getCreatedAt(), $this->orderSettings->checkWindowStart, $this->orderSettings->checkWindowEnd);
    }

    public function checkAllInCurrentWindowAsync(): int {
        if($this->orderSettings->checkWindowStart === null || $this->orderSettings->checkWindowEnd === null) {
            return 0;
        }

        $orders = $this->orderRepository->findAllRange(
            $this->orderSettings->checkWindowStart,
            $this->orderSettings->checkWindowEnd
        );

        foreach($orders as $order) {
            $this->messageBus->dispatch(new CheckOrderMessage($order->getId()));
        }

        return count($orders);
    }
}
