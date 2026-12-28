<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\OrderCheckStart;
use App\Order\Check\OrderChecker;
use App\Settings\OrderSettings;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Without a check window no order is checked, which the school must not take for a check without findings.
 *
 * @implements ProcessorInterface<OrderCheckStart, Response>
 */
readonly class OrderCheckStartProcessor implements ProcessorInterface {

    public function __construct(
        private OrderSettings $orderSettings,
        private OrderChecker $orderChecker
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        if($this->orderSettings->checkWindowStart === null || $this->orderSettings->checkWindowEnd === null) {
            throw new ConflictHttpException('In den Einstellungen fehlt der Zeitraum für die Prüfung.');
        }

        return new JsonResponse([ 'count' => $this->orderChecker->checkAllInCurrentWindowAsync() ], Response::HTTP_ACCEPTED);
    }
}
