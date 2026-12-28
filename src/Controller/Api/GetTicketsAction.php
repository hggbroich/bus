<?php

namespace App\Controller\Api;

use App\Entity\Ticket;
use App\Entity\TicketPaymentInterval;
use App\Repository\TicketRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class GetTicketsAction extends AbstractController {

    /**
     * The bus company names only the product, which stands for a ticket and a payment interval. The school needs both to
     * tell which payment interval a student has. Only this list contains the products, as orders name their ticket too.
     */
    #[Route('/api/tickets')]
    public function __invoke(
        TicketRepositoryInterface $ticketRepository,
        NormalizerInterface $normalizer
    ): JsonResponse {
        $tickets = array_map(fn(Ticket $ticket): array => [
            ...$normalizer->normalize($ticket, 'json'),
            'paymentIntervals' => array_map(fn(TicketPaymentInterval $ticketPaymentInterval): array => [
                'externalId' => $ticketPaymentInterval->getExternalId(),
                'paymentInterval' => $ticketPaymentInterval->getPaymentInterval()
            ], $ticket->getPaymentIntervals()->getValues())
        ], array_values($ticketRepository->findAll()));

        return $this->json($tickets);
    }
}
