<?php

namespace App\Api;

use DateTime;
use ReflectionProperty;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Reads values as the API sends them and reports faults alike for every field.
 */
final class ApiValues {

    /**
     * Only the date counts, so it is sent without time and zone and cannot shift to another day. The date must come back
     * as sent, as PHP turns days that do not exist into later ones.
     */
    public static function parseDate(string $value): DateTime|null {
        $date = DateTime::createFromFormat('!Y-m-d', $value);

        if($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date;
    }

    /**
     * Fields of an update have no default, so a field not sent stays uninitialized. A field sent as null is still sent.
     */
    public static function isSent(object $update, string $field): bool {
        return new ReflectionProperty($update, $field)->isInitialized($update);
    }

    /**
     * A new record needs these fields, whereas a change may leave out any field.
     *
     * @param string[] $fields
     */
    public static function missingFields(object $creation, array $fields): ConstraintViolationList {
        $violations = new ConstraintViolationList();

        foreach($fields as $field) {
            if(!self::isSent($creation, $field)) {
                $violations->add(self::violation('Dieses Feld fehlt.', $field, Collection::MISSING_FIELD_ERROR));
            }
        }

        return $violations;
    }

    /**
     * The value is left out, as it may be an IBAN.
     */
    public static function violation(string $message, string $path, string|null $code): ConstraintViolation {
        return new ConstraintViolation($message, null, [ ], null, $path, null, null, $code);
    }
}
