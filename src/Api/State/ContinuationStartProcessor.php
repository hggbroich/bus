<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\ApiValues;
use App\ApiResource\ContinuationStart;
use App\Order\Continuation\ContinueOrderManager;
use App\Order\Continuation\ContinueOrdersRequest;
use App\Order\OrderWindow;
use App\Repository\OrderRepositoryInterface;
use App\Settings\OrderSettings;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * The orders are continued in the background, so the answer only tells how many are checked. The school reads the result
 * afterwards.
 *
 * @implements ProcessorInterface<ContinuationStart, Response>
 */
readonly class ContinuationStartProcessor implements ProcessorInterface {

    public function __construct(
        private OrderSettings $orderSettings,
        private OrderWindow $orderWindow,
        private OrderRepositoryInterface $orderRepository,
        private ContinueOrderManager $continueOrderManager
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        $this->throwIfViolated(ApiValues::missingFields($data, ContinuationStart::RequiredFields));

        if($data->schoolYear !== $this->orderSettings->schoolYear) {
            throw new ConflictHttpException('In den Einstellungen steht ein anderes Bestellschuljahr.');
        }

        if(!$this->orderWindow->isOpen()) {
            throw new ConflictHttpException('Das Bestellungsfenster ist geschlossen.');
        }

        $this->throwIfViolated($this->findUnknownOrders($data));

        $request = new ContinueOrdersRequest();
        $request->schoolYear = $data->schoolYear;
        $request->excludeGrades = $data->excludeGrades;
        $request->orderIds = $data->orderIds;

        return new JsonResponse([ 'count' => $this->continueOrderManager->continueOrders($request) ], Response::HTTP_ACCEPTED);
    }

    /**
     * An order of another school year would be skipped without notice.
     */
    private function findUnknownOrders(ContinuationStart $start): ConstraintViolationList {
        $violations = new ConstraintViolationList();

        if($start->orderIds === null) {
            return $violations;
        }

        $knownIds = array_map(fn($order): int => $order->getId(), $this->orderRepository->findAllInSchoolYear($start->schoolYear - 1));

        foreach(array_values($start->orderIds) as $index => $orderId) {
            if(!in_array($orderId, $knownIds, true)) {
                $violations->add(ApiValues::violation('Diese Bestellung gibt es im bisherigen Schuljahr nicht.', sprintf('orderIds[%d]', $index), Choice::NO_SUCH_CHOICE_ERROR));
            }
        }

        return $violations;
    }

    private function throwIfViolated(ConstraintViolationList $violations): void {
        if(count($violations) > 0) {
            throw new ValidationException($violations);
        }
    }
}
