<?php

namespace App\Controller\Api;

use App\Api\OrderSerializationContext;
use App\Repository\OrderRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetOrderAction extends AbstractController {

    #[Route('/api/orders/{id}', requirements: [ 'id' => '\d+' ], methods: [ 'GET' ])]
    public function __invoke(
        int $id,
        OrderRepositoryInterface $orderRepository
    ): JsonResponse {
        $order = $orderRepository->findOneById($id) ?? throw $this->createNotFoundException();

        return $this->json($order, context: OrderSerializationContext::create());
    }
}
