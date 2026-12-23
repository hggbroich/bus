<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use App\Api\State\OrderSettingsUpdateProcessor;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What changes with each school year. The other settings are rules the school sets once, so they stay in the admin area.
 * Only fields sent change.
 */
#[ApiResource(
    shortName: 'OrderSettings',
    operations: [
        new Patch(
            uriTemplate: '/order-settings',
            uriVariables: [ ],
            security: "is_granted('" . ApiWriteVoter::CHANGE_SETTINGS . "')",
            securityMessage: 'Dieses Token darf die Einstellungen nicht ändern.',
            collectDenormalizationErrors: true,
            read: false,
            denormalizationContext: StrictInput::Context,
            processor: OrderSettingsUpdateProcessor::class
        )
    ]
)]
class OrderSettingsUpdate {

    /**
     * The checksum the school read with the settings. Without it, the portal cannot tell whether they changed since.
     */
    #[Assert\NotBlank(message: 'Bitte die Prüfsumme aus dem letzten Abruf mitschicken.')]
    public string|null $checksum = null;

    public int $schoolYear;

    /**
     * Only the dates count, so they are sent without time and zone.
     */
    public string|null $windowStart;

    public string|null $windowEnd;

    public string|null $checkWindowStart;

    public string|null $checkWindowEnd;

    public string $effectiveDate;

    #[Assert\Range(min: 0, max: 1000)]
    public float|null $minimumDistanceSekI;

    #[Assert\Range(min: 0, max: 1000)]
    public float|null $minimumDistanceSekII;
}
