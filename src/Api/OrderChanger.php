<?php

namespace App\Api;

use App\ApiResource\OrderCreation;
use App\ApiResource\OrderUpdate;
use App\Entity\FareLevel;
use App\Entity\Gender;
use App\Entity\Order;
use App\Entity\PaymentInterval;
use App\Entity\Ticket;
use App\Repository\CityRepositoryInterface;
use App\Repository\FareLevelRepositoryInterface;
use App\UI\IbanUtils;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Takes the fields sent onto the order and checks them as the portal does. Only fields sent are checked,
 * so data the school leaves alone never stops its change. A field checked against a sent one is checked again, such as
 * the street against a new postal code. All checks run after the checksum is compared, as an outdated order must be read
 * again anyway.
 */
readonly class OrderChanger {

    public const string CITY_WITHOUT_FARE_LEVEL_ERROR = '5f0d6a3e-2c8b-4e47-9b1a-7d4c2e9f8a61';

    public const string TICKET_DOES_NOT_FIT_ERROR = '84334942-2b02-42ea-b3a3-d18112eae194';

    private const array TextFields = [
        'firstname', 'lastname', 'street', 'houseNumber', 'city',
        'depositorFirstname', 'depositorLastname', 'depositorStreet', 'depositorHouseNumber', 'depositorCity', 'depositorEmail'
    ];

    private const array DateFields = [ 'birthday', 'depositorBirthday' ];

    private const array PlainFields = [ 'excludedFromContinuation', 'plz', 'confirmedDistanceToSchool', 'confirmedDistanceToPublicSchool', 'depositorPlz' ];

    private const array DependentFields = [
        'depositorCountry' => 'depositorPlz',
        'depositorPlz' => 'depositorStreet'
    ];

    private const array ValidationGroups = [
        'iban' => [ 'iban' ]
    ];

    /**
     * References are written flat, by the key the school knows.
     */
    private const array ApiFields = [
        'depositorCountry' => 'depositorCountryIsoCode',
        'stop' => 'stopExternalId',
        'publicSchool' => 'publicSchoolNumber',
        'paymentInterval' => 'paymentIntervalId',
        'ticket' => 'ticketId',
        'fareLevel' => 'fareLevelId'
    ];

    public function __construct(
        private ReferenceResolver $resolver,
        private SiblingsChanger $siblingsChanger,
        private CityRepositoryInterface $cityRepository,
        private FareLevelRepositoryInterface $fareLevelRepository,
        private PhoneNumberUtil $phoneNumberUtil,
        private PropertyAccessorInterface $propertyAccessor,
        private ValidatorInterface $validator
    ) {

    }

    public function apply(OrderUpdate|OrderCreation $update, Order $order): ConstraintViolationListInterface {
        $violations = new ConstraintViolationList();
        $changed = [ ];
        $depositorPlz = $order->getDepositorPlz();
        $city = $order->getCity();
        $publicSchool = $order->getPublicSchool();

        foreach(self::TextFields as $field) {
            if(isset($update->$field)) {
                $this->propertyAccessor->setValue($order, $field, StringUtil::trim($update->$field));
                $changed[] = $field;
            }
        }

        foreach(self::DateFields as $field) {
            if(isset($update->$field)) {
                $date = ApiValues::parseDate($update->$field);

                if($date === null) {
                    $violations->add(ApiValues::violation('Bitte ein Datum im Format JJJJ-MM-TT angeben.', $field, Date::INVALID_FORMAT_ERROR));
                } else {
                    $this->propertyAccessor->setValue($order, $field, $date);
                    $changed[] = $field;
                }
            }
        }

        foreach(self::PlainFields as $field) {
            if(!ApiValues::isSent($update, $field)) {
                continue;
            }

            // JSON allows numbers too large for the database, which turn into an infinite float.
            if(is_float($update->$field) && !is_finite($update->$field)) {
                $violations->add(ApiValues::violation('Bitte eine endliche Zahl angeben.', $field, Range::NOT_IN_RANGE_ERROR));
                continue;
            }

            $this->propertyAccessor->setValue($order, $field, $update->$field);
            $changed[] = $field;
        }

        if(isset($update->gender)) {
            $gender = Gender::tryFrom($update->gender);

            if($gender === null) {
                $violations->add(ApiValues::violation('Bitte m, f, d oder o angeben.', 'gender', Choice::NO_SUCH_CHOICE_ERROR));
            } else {
                $order->setGender($gender);
            }
        }

        // An empty customer ID is cleared as well, as reading shows a missing one as null.
        if(ApiValues::isSent($update, 'busCompanyCustomerId')) {
            $customerId = StringUtil::trim($update->busCompanyCustomerId ?? '');
            $order->setBusCompanyCustomerId($customerId === '' ? null : $customerId);
            $changed[] = 'busCompanyCustomerId';
        }

        $references = [
            'depositorCountryIsoCode' => fn(string $isoCode) => $this->resolver->country($isoCode, 'depositorCountryIsoCode', $violations),
            'stopExternalId' => fn(string $externalId) => $this->resolver->stop($externalId, 'stopExternalId', $violations),
            'publicSchoolNumber' => fn(int $schoolNumber) => $this->resolver->school($schoolNumber, 'publicSchoolNumber', $violations),
            'paymentIntervalId' => fn(int $id) => $this->resolver->byId(PaymentInterval::class, $id, 'Diese Zahlweise kennt das Portal nicht.', 'paymentIntervalId', $violations),
            'ticketId' => fn(int $id) => $this->resolver->byId(Ticket::class, $id, 'Dieses Ticket kennt das Portal nicht.', 'ticketId', $violations),
            'fareLevelId' => fn(int $id) => $this->resolver->byId(FareLevel::class, $id, 'Diese Preisstufe kennt das Portal nicht.', 'fareLevelId', $violations)
        ];

        foreach($references as $apiField => $find) {
            if(!ApiValues::isSent($update, $apiField)) {
                continue;
            }

            // A reference sent as null is cleared. A key the portal does not know is reported by the resolver.
            $key = $update->$apiField;
            $value = $key === null ? null : $find($key);

            if($key === null || $value !== null) {
                $field = array_search($apiField, self::ApiFields, true);
                $this->propertyAccessor->setValue($order, $field, $value);
                $changed[] = $field;
            }
        }

        if(isset($update->siblings)) {
            $violations->addAll($this->siblingsChanger->apply($update->siblings, $order));
        }

        if(isset($update->depositorPhoneNumber)) {
            $order->setDepositorPhoneNumber($this->normalizePhoneNumber(StringUtil::trim($update->depositorPhoneNumber)));
            $changed[] = 'depositorPhoneNumber';
        }

        if(isset($update->iban)) {
            $order->setIban(IbanUtils::normalize($update->iban));
            $changed[] = 'iban';
        }

        if(count(array_intersect([ 'ticket', 'paymentInterval' ], $changed)) > 0 && !$this->ticketFitsPaymentInterval($order)) {
            $field = in_array('ticket', $changed, true) ? 'ticketId' : 'paymentIntervalId';
            $violations->add(ApiValues::violation('Dieses Ticket gibt es nicht in dieser Zahlweise.', $field, self::TICKET_DOES_NOT_FIT_ERROR));
        }

        foreach($changed as $field) {
            if(isset(self::DependentFields[$field]) && !in_array(self::DependentFields[$field], $changed, true)) {
                $changed[] = self::DependentFields[$field];
            }
        }

        foreach($changed as $field) {
            foreach($this->validator->validateProperty($order, $field, self::ValidationGroups[$field] ?? null) as $violation) {
                $violations->add(ApiValues::violation((string)$violation->getMessage(), self::ApiFields[$field] ?? $field, $violation->getCode()));
            }
        }

        if($order->getDepositorPlz() !== $depositorPlz && !isset($update->depositorCity) && !$this->depositorCityFitsPlz($order)) {
            $violations->add(ApiValues::violation('Zu dieser Postleitzahl gehört ein anderer Ort. Bitte den Ort mitsenden.', 'depositorCity', Choice::NO_SUCH_CHOICE_ERROR));
        }

        // A confirmed distance belongs to the public school it was measured to. Without one sent along, the distance to
        // another school is not confirmed yet.
        if($order->getPublicSchool() !== $publicSchool && !ApiValues::isSent($update, 'confirmedDistanceToPublicSchool')) {
            $order->setConfirmedDistanceToPublicSchool(0.0);
        }

        // The portal looks up the fare level by the city when the school office later changes the student, the city or the
        // school year of the order. A city the order has already may be sent back unchanged.
        if($order->getCity() !== $city && $order->getCity() !== '' && $this->fareLevelRepository->findOneByCity($order->getCity()) === null) {
            $violations->add(ApiValues::violation('Für diesen Ort gibt es keine Preisstufe.', 'city', self::CITY_WITHOUT_FARE_LEVEL_ERROR));
        }

        return $violations;
    }

    /**
     * The portal knows the cities of German postal codes only.
     */
    private function depositorCityFitsPlz(Order $order): bool {
        if($order->getDepositorPlz() === null || $order->getDepositorCountry()?->getIsoCode() !== 'DE') {
            return true;
        }

        $city = $this->cityRepository->findByPlz($order->getDepositorPlz());

        return $city === null || $city->getName() === $order->getDepositorCity();
    }

    /**
     * A ticket without payment intervals has the same product for each. Otherwise the export needs the product of the
     * payment interval of the order, and would fall back to the default product without notice.
     */
    private function ticketFitsPaymentInterval(Order $order): bool {
        $ticket = $order->getTicket();
        $paymentInterval = $order->getPaymentInterval();

        if($ticket === null || $paymentInterval === null || $ticket->getPaymentIntervals()->isEmpty()) {
            return true;
        }

        foreach($ticket->getPaymentIntervals() as $ticketPaymentInterval) {
            if($ticketPaymentInterval->getPaymentInterval()->getId() === $paymentInterval->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stored as the form of the parents stores it, so the same number never shows up in two ways.
     */
    private function normalizePhoneNumber(string $phoneNumber): string {
        try {
            return $this->phoneNumberUtil->format($this->phoneNumberUtil->parse($phoneNumber, 'DE'), PhoneNumberFormat::E164);
        } catch(NumberParseException) {
            return $phoneNumber;
        }
    }
}
