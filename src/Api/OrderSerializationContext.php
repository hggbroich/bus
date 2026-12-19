<?php

namespace App\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Siblings refer back to their order. Reading and writing share the context, so both return an order the same way,
 * down to whole numbers like a distance of 0 or 5.
 */
class OrderSerializationContext {

    public static function create(): array {
        return [
            AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => function ($object) {
                return $object->getId();
            },
            JsonEncode::OPTIONS => JsonResponse::DEFAULT_ENCODING_OPTIONS
        ];
    }
}
