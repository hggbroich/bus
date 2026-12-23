<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use App\Api\State\StudentUpdateProcessor;
use App\Api\State\StudentUpdateProvider;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes of a student through the API. The school finds the student by the ID of its own system, as it does not keep
 * the ID of the portal. Only fields sent change, so the fields have no default and stay unset when missing.
 */
#[ApiResource(
    shortName: 'Student',
    operations: [
        new Patch(
            uriTemplate: '/students/by-external-id/{externalId}',
            requirements: [ 'externalId' => '[^/]+' ],
            security: "is_granted('" . ApiWriteVoter::WRITE . "')",
            securityMessage: 'Dieses Token darf nicht schreiben.',
            collectDenormalizationErrors: true,
            denormalizationContext: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true
            ],
            provider: StudentUpdateProvider::class,
            processor: StudentUpdateProcessor::class
        )
    ]
)]
class StudentUpdate {

    /**
     * The checksum the school read with the student. Without it, the portal cannot tell whether the student changed since.
     */
    #[Assert\NotBlank(message: 'Bitte die Prüfsumme aus dem letzten Abruf mitschicken.')]
    public string|null $checksum = null;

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

    /**
     * The ID comes from the URL. The serializer ignores it, so an ID sent in the body is reported like an unknown field.
     */
    public function __construct(
        #[ApiProperty(writable: false, identifier: true)]
        #[Ignore]
        public readonly string $externalId
    ) {

    }
}
