<?php

namespace App\Import\Students;

/**
 * The status decides on whether a student may order. The import and the API share the names, so a student gets the same
 * status on either way.
 */
final class StudentStatus {

    public const string Unknown = 'Unbekannt';

    /**
     * Names by the number SchILD uses.
     */
    public const array Names = [
        0 => 'Neuaufnahme',
        1 => 'Warteliste',
        2 => 'Aktive',
        3 => 'Beurlaubt',
        6 => 'Externe',
        8 => 'Abitur',
        9 => 'Abgänger'
    ];
}
