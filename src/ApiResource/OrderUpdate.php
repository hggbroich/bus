<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Patch;
use App\Api\State\OrderDeletionProcessor;
use App\Api\State\OrderUpdateProcessor;
use App\Api\State\OrderUpdateProvider;
use App\Api\StrictInput;
use App\Security\Voter\ApiWriteVoter;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Changes of an order through the API.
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
            denormalizationContext: StrictInput::Context,
            provider: OrderUpdateProvider::class,
            processor: OrderUpdateProcessor::class
        ),
        new Delete(
            uriTemplate: '/orders/{id}',
            requirements: [ 'id' => '\d+' ],
            security: "is_granted('" . ApiWriteVoter::CREATE_AND_DELETE . "')",
            securityMessage: 'Dieses Token darf nicht anlegen und löschen.',
            provider: OrderUpdateProvider::class,
            processor: OrderDeletionProcessor::class
        )
    ]
)]
class OrderUpdate {

    use OrderFields;

    /**
     * The checksum the school read with the order. Without it, the portal cannot tell whether the order changed since.
     */
    #[Assert\NotBlank(message: 'Bitte die Prüfsumme aus dem letzten Abruf mitschicken.')]
    public string|null $checksum = null;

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
