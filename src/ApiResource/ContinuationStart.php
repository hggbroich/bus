<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Api\State\ContinuationStartProcessor;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Starts the continuation as the admin area does. It places orders, so it takes the right to create.
 */
#[ApiResource(
    shortName: 'ContinuationStart',
    operations: [
        new Post(
            uriTemplate: '/continuations',
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            collectDenormalizationErrors: true,
            denormalizationContext: StrictInput::Context,
            processor: ContinuationStartProcessor::class
        )
    ]
)]
class ContinuationStart {

    public const array RequiredFields = [ 'schoolYear', 'excludeGrades' ];

    /**
     * The school year of the new orders. It must be the one in the settings, so the school does not start the
     * continuation for another one by mistake.
     */
    #[ApiProperty(identifier: true)]
    public int $schoolYear;

    /**
     * Required even if empty, as forgotten grades would get orders nobody wants.
     *
     * @var string[]
     */
    #[Assert\All([ new Assert\NotBlank ])]
    public array $excludeGrades;

    /**
     * Continues these orders only. Without a list, all orders of the previous school year are continued.
     *
     * @var int[]|null
     */
    #[Assert\Count(min: 1)]
    public array|null $orderIds = null;
}
