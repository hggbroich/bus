<?php

namespace App\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names the records in the way, so the school can look at them. Otherwise in the form API Platform reports errors in.
 */
final class ConflictResponse {

    /**
     * @param array<string, mixed> $details
     */
    public static function create(string $message, array $details): JsonResponse {
        return new JsonResponse([
            'title' => 'An error occurred',
            'detail' => $message,
            'status' => Response::HTTP_CONFLICT,
            'type' => '/errors/409',
            ...$details
        ], Response::HTTP_CONFLICT, [ 'Content-Type' => 'application/problem+json' ]);
    }
}
