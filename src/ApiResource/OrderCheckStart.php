<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\State\OrderCheckStartProcessor;
use App\Security\Voter\ApiWriteVoter;

/**
 * Starts the check of all orders as the admin area does. It only stores whether an order is correct, so the right to
 * write is enough.
 */
#[ApiResource(
    shortName: 'OrderCheckStart',
    operations: [
        new Post(
            uriTemplate: '/order-checks',
            security: "is_granted('" . ApiWriteVoter::WRITE . "')",
            securityMessage: 'Dieses Token darf nicht schreiben.',
            input: false,
            processor: OrderCheckStartProcessor::class
        )
    ]
)]
class OrderCheckStart {

}
