<?php

namespace App\Api;

use Doctrine\Common\Collections\Collection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Siblings refer back to their order. Reading and writing share the context, so both return an order the same way,
 * down to whole numbers like a distance of 0 or 5. Siblings are listed without the keys of their collection, which keeps
 * a gap after an entry was removed and would turn the list into an object.
 */
class OrderSerializationContext {

    public static function create(): array {
        return [
            AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => function ($object) {
                return $object->getId();
            },
            AbstractNormalizer::CALLBACKS => [
                'siblings' => fn(mixed $siblings): mixed => $siblings instanceof Collection ? array_values($siblings->toArray()) : $siblings
            ],
            JsonEncode::OPTIONS => JsonResponse::DEFAULT_ENCODING_OPTIONS
        ];
    }
}
