<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\State\OrderCreationProcessor;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A new order through the API. The school calculates ticket and fare level itself, and the ticket depends on the
 * siblings, so all of them must be sent. Data of the child not sent come from the student, as in the admin area.
 */
#[ApiResource(
    shortName: 'OrderCreation',
    operations: [
        new Post(
            uriTemplate: '/orders',
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            collectDenormalizationErrors: true,
            denormalizationContext: StrictInput::Context,
            processor: OrderCreationProcessor::class
        )
    ]
)]
class OrderCreation {

    use OrderFields;

    public const array RequiredFields = [ 'studentExternalId', 'schoolYear', 'ticketId', 'fareLevelId', 'siblings' ];

    public const array AccountFields = [
        'depositorFirstname', 'depositorLastname', 'depositorBirthday', 'depositorStreet', 'depositorHouseNumber', 'depositorPlz',
        'depositorCity', 'depositorCountryIsoCode', 'depositorPhoneNumber', 'depositorEmail', 'iban'
    ];

    #[ApiProperty(identifier: true)]
    public string $studentExternalId;

    /**
     * The first year of the school year, so 2026 stands for 2026/27.
     */
    #[Assert\Range(min: 2000, max: 2099)]
    public int $schoolYear;

    /**
     * Takes the account from an order of the student or of a sibling. The school cannot send the IBAN of an order again, as
     * the portal returns it encrypted only.
     */
    public int $accountFromOrderId;
}
