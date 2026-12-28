<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Patch;
use App\Api\State\StudentDeletionProcessor;
use App\Api\State\StudentUpdateProcessor;
use App\Api\State\StudentUpdateProvider;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes of a student through the API. The school finds the student by the ID of its own system, as it does not keep
 * the ID of the portal.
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
            denormalizationContext: StrictInput::Context,
            provider: StudentUpdateProvider::class,
            processor: StudentUpdateProcessor::class
        ),
        new Delete(
            uriTemplate: '/students/by-external-id/{externalId}',
            requirements: [ 'externalId' => '[^/]+' ],
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            provider: StudentUpdateProvider::class,
            processor: StudentDeletionProcessor::class
        )
    ]
)]
class StudentUpdate {

    use StudentFields;

    /**
     * The checksum the school read with the student. Without it, the portal cannot tell whether the student changed since.
     */
    #[Assert\NotBlank(message: 'Bitte die Prüfsumme aus dem letzten Abruf mitschicken.')]
    public string|null $checksum = null;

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
