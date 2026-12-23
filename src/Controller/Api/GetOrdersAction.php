<?php

namespace App\Controller\Api;

use App\Api\OrderSerializationContext;
use App\Repository\OrderRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

class GetOrdersAction extends AbstractController {

    #[Route('/api/orders', methods: [ 'GET' ])]
    public function __invoke(
        OrderRepositoryInterface $orderRepository,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] OrderFilterRequest $filter
    ): JsonResponse {
        $orders = $filter->schoolYear !== null
            ? $orderRepository->findAllInSchoolYear($filter->schoolYear)
            : $orderRepository->findAllRange($filter->start, $filter->end);

        return $this->json($orders, context: OrderSerializationContext::create());
    }
}
