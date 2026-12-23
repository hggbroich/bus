<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\State\FareLevelCreationProcessor;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A fare level for a city which has none yet, so a student may move there. Existing fare levels change in the admin area
 * only, as orders refer to them.
 */
#[ApiResource(
    shortName: 'FareLevelCreation',
    operations: [
        new Post(
            uriTemplate: '/fare-levels',
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            collectDenormalizationErrors: true,
            denormalizationContext: StrictInput::Context,
            processor: FareLevelCreationProcessor::class
        )
    ]
)]
class FareLevelCreation {

    #[ApiProperty(identifier: true)]
    #[Assert\NotBlank(normalizer: [ StringUtil::class, 'trim' ])]
    #[Assert\Length(max: 255)]
    public string $city;

    #[Assert\NotBlank(normalizer: [ StringUtil::class, 'trim' ])]
    #[Assert\Length(max: 255)]
    public string $level;

    /**
     * Shown to the school office only. Without one, the fare level is named after its city.
     */
    #[Assert\Length(max: 255)]
    public string|null $name = null;
}
