<?php

namespace App\Controller\Api;

use App\Order\Check\OrderChecker;
use App\Order\Check\Violation;
use App\Repository\OrderRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class GetOrderCheckAction extends AbstractController {

    /**
     * The order itself only tells that something is wrong, not what. Reading must not change the order, so the result is
     * not stored.
     */
    #[Route('/api/orders/{id}/check', requirements: [ 'id' => '\d+' ], methods: [ 'GET' ])]
    public function __invoke(
        int $id,
        OrderRepositoryInterface $orderRepository,
        OrderChecker $orderChecker,
        TranslatorInterface $translator
    ): JsonResponse {
        $order = $orderRepository->findOneById($id) ?? throw $this->createNotFoundException();

        return $this->json([
            'orderId' => $order->getId(),
            'isChecked' => $orderChecker->isInCheckWindow($order),
            'violations' => array_map(fn(Violation $violation): array => [
                'code' => $violation->messageKey,
                'message' => $translator->trans($violation->messageKey, $violation->messageParameters),
                'otherOrderId' => $violation->otherOrderId
            ], $orderChecker->check($order, markOrdersIncorrect: false)->violations)
        ]);
    }
}
