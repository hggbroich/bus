<?php

namespace App\Controller\Api;

use App\Repository\PaymentIntervalRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetPaymentIntervalsAction extends AbstractController {

    #[Route('/api/payment-intervals')]
    public function __invoke(
        PaymentIntervalRepositoryInterface $paymentIntervalRepository
    ): JsonResponse {
        $paymentIntervals = $paymentIntervalRepository->findAll();
        return $this->json($paymentIntervals);
    }
}
