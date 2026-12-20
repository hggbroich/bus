<?php

namespace App\Validator;

use Attribute;
use Symfony\Component\Validator\Constraint;

#[Attribute(Attribute::TARGET_PROPERTY)]
class NotAMinor extends Constraint {
    public const string IS_A_MINOR_ERROR = 'f9ea0998-8ea4-48ac-8168-0decf6db0564';

    protected const array ERROR_NAMES = [
        self::IS_A_MINOR_ERROR => 'IS_A_MINOR_ERROR'
    ];

    public string $message = 'Deposit owner must not be a minor at {{ date }}.';

    public function __construct(mixed $options = null, ?array $groups = null, mixed $payload = null) {
        parent::__construct($options, $groups, $payload);
    }
}
