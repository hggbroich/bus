<?php

namespace App\Api;

use App\ApiResource\OrderUpdate;
use App\Entity\Order;
use App\Repository\CityRepositoryInterface;
use App\Repository\CountryRepositoryInterface;
use App\UI\IbanUtils;
use DateTime;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Takes the fields sent onto the order and checks them as the form of the parents does. Only fields sent are checked,
 * so data the school leaves alone never stops its change. A field checked against a sent one is checked again, such as
 * the street against a new postal code. All checks run after the checksum is compared, as an outdated order must be read
 * again anyway.
 */
readonly class OrderChanger {

    private const array TextFields = [
        'depositorFirstname', 'depositorLastname', 'depositorStreet', 'depositorHouseNumber', 'depositorCity', 'depositorEmail'
    ];

    private const array DependentFields = [
        'depositorCountry' => 'depositorPlz',
        'depositorPlz' => 'depositorStreet'
    ];

    private const array ValidationGroups = [
        'iban' => [ 'iban' ]
    ];

    private const array ApiFields = [
        'depositorCountry' => 'depositorCountryIsoCode'
    ];

    public function __construct(
        private CityRepositoryInterface $cityRepository,
        private CountryRepositoryInterface $countryRepository,
        private PhoneNumberUtil $phoneNumberUtil,
        private PropertyAccessorInterface $propertyAccessor,
        private ValidatorInterface $validator
    ) {

    }

    public function apply(OrderUpdate $update, Order $order): ConstraintViolationListInterface {
        $violations = new ConstraintViolationList();
        $changed = [ ];
        $depositorPlz = $order->getDepositorPlz();

        foreach(self::TextFields as $field) {
            if(isset($update->$field)) {
                $this->propertyAccessor->setValue($order, $field, StringUtil::trim($update->$field));
                $changed[] = $field;
            }
        }

        if(isset($update->depositorBirthday)) {
            $birthday = DateTime::createFromFormat('!Y-m-d', $update->depositorBirthday);

            // The date must come back as sent, as PHP turns days that do not exist into later ones.
            if($birthday === false || $birthday->format('Y-m-d') !== $update->depositorBirthday) {
                $violations->add($this->createViolation('Bitte ein Datum im Format JJJJ-MM-TT angeben.', 'depositorBirthday', Date::INVALID_FORMAT_ERROR));
            } else {
                $order->setDepositorBirthday($birthday);
                $changed[] = 'depositorBirthday';
            }
        }

        if(isset($update->depositorPlz)) {
            $order->setDepositorPlz($update->depositorPlz);
            $changed[] = 'depositorPlz';
        }

        if(isset($update->depositorCountryIsoCode)) {
            $country = $this->countryRepository->findOneByIsoCode($update->depositorCountryIsoCode);

            if($country === null) {
                $violations->add($this->createViolation('Dieses Land kennt das Portal nicht.', 'depositorCountryIsoCode', Choice::NO_SUCH_CHOICE_ERROR));
            } else {
                $order->setDepositorCountry($country);
                $changed[] = 'depositorCountry';
            }
        }

        if(isset($update->depositorPhoneNumber)) {
            $order->setDepositorPhoneNumber($this->normalizePhoneNumber(StringUtil::trim($update->depositorPhoneNumber)));
            $changed[] = 'depositorPhoneNumber';
        }

        if(isset($update->iban)) {
            $order->setIban(IbanUtils::normalize($update->iban));
            $changed[] = 'iban';
        }

        foreach($changed as $field) {
            if(isset(self::DependentFields[$field]) && !in_array(self::DependentFields[$field], $changed, true)) {
                $changed[] = self::DependentFields[$field];
            }
        }

        foreach($changed as $field) {
            foreach($this->validator->validateProperty($order, $field, self::ValidationGroups[$field] ?? null) as $violation) {
                $violations->add($this->createViolation((string)$violation->getMessage(), self::ApiFields[$field] ?? $field, $violation->getCode()));
            }
        }

        if($order->getDepositorPlz() !== $depositorPlz && !isset($update->depositorCity) && !$this->depositorCityFitsPlz($order)) {
            $violations->add($this->createViolation('Zu dieser Postleitzahl gehört ein anderer Ort. Bitte den Ort mitsenden.', 'depositorCity', Choice::NO_SUCH_CHOICE_ERROR));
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
     * Stored as the form of the parents stores it, so the same number never shows up in two ways.
     */
    private function normalizePhoneNumber(string $phoneNumber): string {
        try {
            return $this->phoneNumberUtil->format($this->phoneNumberUtil->parse($phoneNumber, 'DE'), PhoneNumberFormat::E164);
        } catch(NumberParseException) {
            return $phoneNumber;
        }
    }

    /**
     * The value is left out, as it may be an IBAN.
     */
    private function createViolation(string $message, string $field, string|null $code): ConstraintViolation {
        return new ConstraintViolation($message, null, [ ], null, $field, null, null, $code);
    }
}
