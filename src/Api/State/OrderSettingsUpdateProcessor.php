<?php

namespace App\Api\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Api\ApiValues;
use App\Api\Checksum;
use App\Api\OrderSettingsView;
use App\ApiResource\OrderSettingsUpdate;
use App\Doctrine\LockingTransaction;
use App\Entity\Setting;
use App\Order\Continuation\ContinuationSettingsLock;
use App\Settings\OrderSettings;
use App\Utils\DistanceUtils;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\SettingsBundle\Exception\SettingsNotValidException;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Works on a copy as the admin area does, so faulty values never reach the settings in use. The stored settings stay
 * locked from comparing the checksum to saving.
 *
 * @implements ProcessorInterface<OrderSettingsUpdate, Response>
 */
readonly class OrderSettingsUpdateProcessor implements ProcessorInterface {

    private const array DateFields = [ 'windowStart', 'windowEnd', 'checkWindowStart', 'checkWindowEnd', 'effectiveDate' ];

    private const array PlainFields = [ 'schoolYear' ];

    private const array DistanceFields = [ 'minimumDistanceSekI', 'minimumDistanceSekII' ];

    public function __construct(
        private LockingTransaction $transaction,
        private EntityManagerInterface $em,
        private SettingsManagerInterface $settingsManager,
        private Checksum $checksum,
        private ContinuationSettingsLock $continuationSettingsLock,
        private ValidatorInterface $validator,
        private OrderSettingsView $view,
        private SerializerInterface $serializer
    ) {

    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response {
        try {
            $settings = $this->transaction->run(function() use($data): OrderSettings {
                $this->lockSettings();
                $settings = $this->settingsManager->createTemporaryCopy(OrderSettings::class);

                if(!hash_equals($this->checksum->forOrderSettings($settings), $data->checksum)) {
                    throw new PreconditionFailedHttpException('Die Einstellungen wurden inzwischen geändert. Bitte neu abrufen.');
                }

                $violations = $this->apply($data, $settings);

                if(count($violations) > 0) {
                    throw new ValidationException($violations);
                }

                if($this->continuationSettingsLock->forbids($this->settingsManager->get(OrderSettings::class), $settings)) {
                    throw new ConflictHttpException('Die Fortschreibung läuft noch. Bitte danach erneut versuchen.');
                }

                $this->settingsManager->mergeTemporaryCopy($settings);
                $this->settingsManager->save($settings);

                return $settings;
            });
        } catch(SettingsNotValidException) {
            throw new ConflictHttpException('Die Einstellungen der Bestellungen sind noch unvollständig. Bitte zuerst im Admin-Bereich ergänzen.');
        } catch(RetryableException) {
            throw new ServiceUnavailableHttpException(5, 'Die Einstellungen werden gerade bearbeitet. Bitte erneut versuchen.');
        }

        return new JsonResponse($this->serializer->serialize($this->view->create($settings), 'json', [ 'json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS ]), json: true);
    }

    /**
     * The settings are stored as a whole, so a second change based on the same state would undo the first one.
     */
    private function lockSettings(): void {
        foreach($this->em->getRepository(Setting::class)->findAll() as $setting) {
            $this->em->refresh($setting, LockMode::PESSIMISTIC_WRITE);
        }

        $this->settingsManager->reload(OrderSettings::class);
    }

    private function apply(OrderSettingsUpdate $update, OrderSettings $settings): ConstraintViolationList {
        $violations = new ConstraintViolationList();

        foreach(self::PlainFields as $field) {
            if(ApiValues::isSent($update, $field)) {
                $settings->$field = $update->$field;
            }
        }

        foreach(self::DistanceFields as $field) {
            if(ApiValues::isSent($update, $field)) {
                $settings->$field = $update->$field === null ? null : DistanceUtils::round($update->$field);
            }
        }

        foreach(self::DateFields as $field) {
            if(!ApiValues::isSent($update, $field)) {
                continue;
            }

            $date = $update->$field === null ? null : ApiValues::parseDate($update->$field);

            if($date === null && $update->$field !== null) {
                $violations->add(ApiValues::violation('Bitte ein Datum im Format JJJJ-MM-TT angeben.', $field, Date::INVALID_FORMAT_ERROR));
                continue;
            }

            $settings->$field = $date;
        }

        // An end which is not sent must still fit the new start.
        foreach([ 'schoolYear', 'windowEnd', 'checkWindowEnd' ] as $field) {
            foreach($this->validator->validateProperty($settings, $field) as $violation) {
                $violations->add(ApiValues::violation((string)$violation->getMessage(), $field, $violation->getCode()));
            }
        }

        return $violations;
    }
}
