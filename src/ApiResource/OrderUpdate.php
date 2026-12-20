<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use App\Api\State\OrderUpdateProcessor;
use App\Api\State\OrderUpdateProvider;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes of an order through the API. Only fields sent change, so the fields of the order have no default and stay
 * unset when missing. Fields the API does not know are reported like faulty ones, so the school never takes an ignored
 * field for a saved one.
 */
#[ApiResource(
    shortName: 'Order',
    operations: [
        new Patch(
            uriTemplate: '/orders/{id}',
            requirements: [ 'id' => '\d+' ],
            security: "is_granted('" . ApiWriteVoter::WRITE . "')",
            securityMessage: 'Dieses Token darf nicht schreiben.',
            collectDenormalizationErrors: true,
            denormalizationContext: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true
            ],
            provider: OrderUpdateProvider::class,
            processor: OrderUpdateProcessor::class
        )
    ]
)]
class OrderUpdate {

    /**
     * The checksum the school read with the order. Without it, the portal cannot tell whether the order changed since.
     */
    #[Assert\NotBlank(message: 'Bitte die Prüfsumme aus dem letzten Abruf mitschicken.')]
    public string|null $checksum = null;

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

    /**
     * The id comes from the URL. The serializer ignores it, so an id sent in the body is reported like an unknown field.
     */
    public function __construct(
        #[ApiProperty(writable: false, identifier: true)]
        #[Ignore]
        public readonly int $id
    ) {

    }
}
