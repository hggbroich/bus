<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\State\StudentCreationProcessor;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A new student through the API, as the import of students creates one. The portal needs name, birthday, address and
 * status at once, the other fields may follow.
 */
#[ApiResource(
    shortName: 'StudentCreation',
    operations: [
        new Post(
            uriTemplate: '/students',
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            collectDenormalizationErrors: true,
            denormalizationContext: StrictInput::Context,
            processor: StudentCreationProcessor::class
        )
    ]
)]
class StudentCreation {

    use StudentFields;

    public const array RequiredFields = [ 'status', 'firstname', 'lastname', 'birthday', 'gender', 'street', 'city', 'entranceDate' ];

    /**
     * The ID in the system of the school. It is part of addresses of the API, so it cannot contain a slash.
     */
    #[ApiProperty(identifier: true)]
    #[Assert\NotBlank(normalizer: [ StringUtil::class, 'trim' ])]
    #[Assert\Length(max: 255)]
    #[Assert\Regex('~/~', match: false)]
    public string $externalId;
}
