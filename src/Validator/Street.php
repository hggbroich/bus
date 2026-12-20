<?php

namespace App\Validator;

use Attribute;
use Symfony\Component\Validator\Constraint;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Street extends Constraint {
    public const string UNKNOWN_STREET_ERROR = 'aa5200ab-169b-4edb-bc83-50a9fe9007ed';

    protected const array ERROR_NAMES = [
        self::UNKNOWN_STREET_ERROR => 'UNKNOWN_STREET_ERROR'
    ];


    public string $message = 'Street {{ name }} is not recognized. Did you misspelled it? {{ related }}';

    public function __construct(
        public string $plzPropertyPath,
        mixed $options = null,
        ?array $groups = null,
        mixed $payload = null
    ) {
        parent::__construct($options, $groups, $payload);
    }
}
