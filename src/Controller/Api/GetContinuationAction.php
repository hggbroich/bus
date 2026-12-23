<?php

namespace App\Controller\Api;

use App\Order\Continuation\ContinuationOverview;
use App\Order\Continuation\ContinuationQueue;
use App\Order\Continuation\ContinuationRow;
use App\Order\OrderWindow;
use App\Order\Requirements\Violation;
use App\Settings\OrderSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class GetContinuationAction extends AbstractController {

    /**
     * Before the start, this shows what the continuation would do, afterwards what became of the orders. The requirements
     * belong to the school year in the settings, so the portal can answer for that one only.
     *
     * @param string[] $excludeGrades
     */
    #[Route('/api/continuations/{schoolYear}', requirements: [ 'schoolYear' => '\d{4}' ], methods: [ 'GET' ])]
    public function __invoke(
        int $schoolYear,
        OrderSettings $orderSettings,
        OrderWindow $orderWindow,
        ContinuationOverview $overview,
        ContinuationQueue $queue,
        TranslatorInterface $translator,
        #[MapQueryParameter] array $excludeGrades = [ ]
    ): JsonResponse {
        if($orderSettings->schoolYear !== $schoolYear) {
            throw new ConflictHttpException('In den Einstellungen steht ein anderes Bestellschuljahr.');
        }

        return $this->json([
            'schoolYear' => $schoolYear,
            'isWindowOpen' => $orderWindow->isOpen(),
            'waiting' => $queue->countWaiting($schoolYear),
            'failed' => $queue->countFailed($schoolYear),
            'orders' => array_map(fn(ContinuationRow $row): array => [
                'orderId' => $row->previousOrder->getId(),
                'studentExternalId' => $row->previousOrder->getStudent()->getExternalId(),
                'state' => $row->result->state->value,
                'newOrderId' => $row->newOrder?->getId(),
                'reasons' => array_map(fn(Violation $reason): array => [
                    'code' => $reason->messageKey,
                    'message' => $translator->trans($reason->messageKey, $reason->messageParameters)
                ], $row->result->reasons)
            ], $overview->create($schoolYear, $excludeGrades))
        ]);
    }
}
