<?php

namespace App\ApiResource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * What the school may send about an order, whether it creates or changes one. Only fields sent count, so the fields have
 * no default and stay unset when missing.
 */
trait OrderFields {

    /**
     * The first year of the school year, so 2026 stands for 2026/27.
     */
    #[Assert\Range(min: 2000, max: 2099)]
    public int $schoolYear;

    public bool $excludedFromContinuation;

    public string $firstname;

    public string $lastname;

    public string $birthday;

    /**
     * As in reading: m, f, d or o.
     */
    public string $gender;

    public string $street;

    public string $houseNumber;

    /**
     * Null clears it, as reading shows a missing one so.
     */
    public int|null $plz;

    public string $city;

    public string|null $busCompanyCustomerId;

    public string|null $stopExternalId;

    public int|null $publicSchoolNumber;

    public float $confirmedDistanceToSchool;

    public float $confirmedDistanceToPublicSchool;

    /**
     * Payment interval, ticket and fare level are catalogs of the portal, so their id as in reading is the key.
     */
    public int|null $paymentIntervalId;

    public int $ticketId;

    public int $fareLevelId;

    /**
     * Always the whole list. Entries missing in it are removed.
     *
     * @var SiblingUpdate[]
     */
    public array $siblings;

    public string $depositorFirstname;

    public string $depositorLastname;

    /**
     * Only the date counts. Sent without time and zone, it cannot shift to another day.
     */
    public string $depositorBirthday;

    public string $depositorStreet;

    public string $depositorHouseNumber;

    public int $depositorPlz;

    public string $depositorCity;

    /**
     * References are written flat, by the key the school knows.
     */
    public string $depositorCountryIsoCode;

    public string $depositorPhoneNumber;

    public string $depositorEmail;

    /**
     * The full IBAN, so the portal checks and encrypts it as an input of the parents.
     */
    public string $iban;
}
