<?php

namespace App\Order\Check;

use App\Entity\Order;
use App\Settings\OrderSettings;
use Override;
use SchulIT\CommonBundle\Helper\DateHelper;

/**
 * The distance to the nearest public gymnasium decides on the ticket. Another school may be assigned by an import of
 * distances, which parents cannot see.
 */
readonly class PublicSchoolIsGymnasiumCheck implements CheckInterface {

    public function __construct(
        private OrderSettings $orderSettings,
        private DateHelper $dateHelper
    ) { }

    #[Override]
    public function check(Order $order): array {
        if($this->orderSettings->checkWindowStart === null || $this->orderSettings->checkWindowEnd === null) {
            return [ ];
        }

        if(!$this->dateHelper->isBetween($order->getCreatedAt(), $this->orderSettings->checkWindowStart, $this->orderSettings->checkWindowEnd)) {
            return [ ];
        }

        if($order->getPublicSchool() === null || !$order->getPublicSchool()->isKnownToBeNoPublicGymnasium()) {
            return [ ];
        }

        return [
            new Violation(null, 'orders.checks.public_school_no_gymnasium.message')
        ];
    }
}
