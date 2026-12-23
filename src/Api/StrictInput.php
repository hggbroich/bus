<?php

namespace App\Api;

use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Fields the API does not know are reported like faulty ones, so the school never takes an ignored field for a saved
 * one.
 */
final class StrictInput {

    public const array Context = [
        AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true
    ];
}
