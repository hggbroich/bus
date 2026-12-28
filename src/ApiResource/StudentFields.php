<?php

namespace App\ApiResource;

/**
 * What the school may send about a student, whether it creates or changes one. Only fields sent count, so the fields have
 * no default and stay unset when missing.
 */
trait StudentFields {

    public string $status;

    public string $firstname;

    public string $lastname;

    public string|null $email;

    public string|null $grade;

    public string $birthday;

    /**
     * As in reading: m, f, d or o.
     */
    public string $gender;

    public string $street;

    public string $houseNumber;

    public int|null $plz;

    public string $city;

    public string $entranceDate;

    public string|null $leaveDate;

    public string|null $busCompanyCustomerId;

    public bool $sgb12;

    public string|null $stopExternalId;

    public int|null $publicSchoolNumber;

    /**
     * Payment intervals are a catalog of the portal, so their id as in reading is the key.
     */
    public int|null $paymentIntervalId;

    /**
     * The distances as the parents entered them. The school may correct them without confirming them.
     */
    public float $distanceToSchool;

    public float $distanceToPublicSchool;

    /**
     * Distances the school confirms. 0 means not confirmed. If the school set a minimum distance, parents cannot order
     * before the distance to the school is confirmed.
     */
    public float $confirmedDistanceToSchool;

    public float $confirmedDistanceToPublicSchool;
}
