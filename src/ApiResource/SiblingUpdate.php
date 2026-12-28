<?php

namespace App\ApiResource;

/**
 * A sibling within the list of an order. An entry that stays carries its id, a new one has none. Each entry names either
 * the student at the school or the school of the sibling.
 */
class SiblingUpdate {

    public int|null $id = null;

    public string|null $firstname = null;

    public string|null $lastname = null;

    public string|null $birthday = null;

    public string|null $studentAtSchoolExternalId = null;

    public int|null $schoolNumber = null;
}
