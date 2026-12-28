<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\OrderUpdate;
use App\Repository\OrderRepositoryInterface;
use Override;

/**
 * Starts without any value of the order, so a request without a checksum fails instead of passing with the current one.
 *
 * @implements ProviderInterface<OrderUpdate>
 */
readonly class OrderUpdateProvider implements ProviderInterface {

    public function __construct(
        private OrderRepositoryInterface $orderRepository
    ) {

    }

    #[Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): OrderUpdate|null {
        $order = $this->orderRepository->findOneById((int)$uriVariables['id']);

        if($order === null) {
            return null;
        }

        return new OrderUpdate($order->getId());
    }
}
