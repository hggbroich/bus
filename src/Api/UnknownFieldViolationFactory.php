<?php

namespace App\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\DenormalizationViolationFactoryInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Reports fields the API does not know with 422 and the name of the field, like any other faulty field, so the school
 * finds all errors of a request in one list.
 */
#[AsDecorator('api_platform.state.denormalization_violation_factory')]
readonly class UnknownFieldViolationFactory implements DenormalizationViolationFactoryInterface {

    public function __construct(
        #[AutowireDecorated] private DenormalizationViolationFactoryInterface $inner
    ) {

    }

    #[Override]
    public function handle(NotNormalizableValueException|PartialDenormalizationException $exception, Operation $operation): void {
        $unknownFields = $exception instanceof PartialDenormalizationException ? $exception->getExtraAttributesError()?->getExtraAttributes() ?? [ ] : [ ];

        if($unknownFields === [ ]) {
            $this->inner->handle($exception, $operation);
            return;
        }

        $violations = new ConstraintViolationList();

        try {
            $this->inner->handle($exception, $operation);
        } catch(ValidationException $e) {
            $violations->addAll($e->getConstraintViolationList());
        }

        foreach($unknownFields as $field) {
            $violations->add(new ConstraintViolation('Dieses Feld kennt die Schnittstelle nicht.', null, [ ], null, $field, null, null, Collection::NO_SUCH_FIELD_ERROR));
        }

        throw new ValidationException($violations);
    }
}
