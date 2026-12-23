<?php

namespace App\Api;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionRequiredHttpException;

/**
 * Deleting has no body, so the checksum of the last read comes in the header If-Match, in quotes as HTTP wants it. The
 * star, which matches everything, is refused, as nobody could tell then whether the record changed since.
 */
final class ChecksumHeader {

    public static function read(Request $request): string {
        $header = $request->headers->get('If-Match');

        if($header === null) {
            throw new PreconditionRequiredHttpException('Bitte die Prüfsumme aus dem letzten Abruf im Kopf „If-Match“ mitschicken.');
        }

        if(preg_match('/^"([0-9a-f]{64})"$/', trim($header), $match) !== 1) {
            throw new BadRequestHttpException('Der Kopf „If-Match“ muss genau eine Prüfsumme in Anführungszeichen enthalten.');
        }

        return $match[1];
    }
}
