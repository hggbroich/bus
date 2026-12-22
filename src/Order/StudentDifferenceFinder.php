<?php

namespace App\Order;

use App\Entity\Gender;
use App\Entity\Order;
use App\Entity\School;
use DateTime;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An order keeps the data it was placed with, even if the school corrects the student. A correction may have to reach the
 * order as well, a move often must not. The portal cannot tell them apart, so it shows the difference to the school.
 */
readonly class StudentDifferenceFinder {

    public function __construct(
        private CurrentSchoolYear $currentSchoolYear,
        private TranslatorInterface $translator
    ) { }

    /**
     * Orders of earlier school years are done, so nobody has to compare them.
     *
     * @return StudentDifference[]
     */
    public function find(Order $order): array {
        if($order->getSchoolYear() < $this->currentSchoolYear->get()) {
            return [ ];
        }

        $student = $order->getStudent();
        $differences = [
            $this->compare('Vorname', $order->getFirstname(), $student->getFirstname()),
            $this->compare('Nachname', $order->getLastname(), $student->getLastname()),
            $this->compare('Geburtstag', $this->formatDate($order->getBirthday()), $this->formatDate($student->getBirthday())),
            $this->compare('Geschlecht', $this->formatGender($order->getGender()), $this->formatGender($student->getGender())),
            $this->compare('Straße', $order->getStreet(), $student->getStreet()),
            $this->compare('Hausnummer', $order->getHouseNumber(), $student->getHouseNumber()),
            $this->compare('PLZ', $this->formatNumber($order->getPlz()), $this->formatNumber($student->getPlz())),
            $this->compare('Ort', $order->getCity(), $student->getCity()),
            $this->compare('Kundennummer Busunternehmen', $order->getBusCompanyCustomerId(), $student->getBusCompanyCustomerId()),
            $this->compare('Zahlungsintervall', $order->getPaymentInterval()?->name, $student->getPaymentInterval()?->name),
            $this->compare('Haltestelle', $order->getStop()?->getName(), $student->getStop()?->getName()),
            $this->compare('Öffentliche Schule', $this->formatSchool($order->getPublicSchool()), $this->formatSchool($student->getPublicSchool())),
            $this->compare('Distanz zur Schule (geprüft)', $this->formatDistance($order->getConfirmedDistanceToSchool()), $this->formatDistance($student->getConfirmedDistanceToSchool())),
            $this->compare('Distanz zur öffentlichen Schule (geprüft)', $this->formatDistance($order->getConfirmedDistanceToPublicSchool()), $this->formatDistance($student->getConfirmedDistanceToPublicSchool())),
            $this->compare('SGB12', $order->isSgb12() ? 'Ja' : 'Nein', $student->isSgb12() ? 'Ja' : 'Nein')
        ];

        // The ticket depends on the birthdays of the siblings
        foreach($order->getSiblings() as $sibling) {
            $student = $sibling->getStudentAtSchool();

            if($student === null) {
                continue;
            }

            $name = sprintf('%s %s', $student->getFirstname(), $student->getLastname());
            $differences[] = $this->compare(sprintf('Vorname des Geschwisters %s', $name), $sibling->getFirstname(), $student->getFirstname());
            $differences[] = $this->compare(sprintf('Nachname des Geschwisters %s', $name), $sibling->getLastname(), $student->getLastname());
            $differences[] = $this->compare(sprintf('Geburtstag des Geschwisters %s', $name), $this->formatDate($sibling->getBirthday()), $this->formatDate($student->getBirthday()));
        }

        return array_values(array_filter($differences));
    }

    /**
     * Nobody may have completed the student, so a value missing there does not question the one of the order.
     */
    private function compare(string $label, string|null $valueOfOrder, string|null $valueOfStudent): StudentDifference|null {
        if($valueOfStudent === null || $valueOfStudent === '' || $valueOfOrder === $valueOfStudent) {
            return null;
        }

        return new StudentDifference($label, $valueOfOrder === '' ? null : $valueOfOrder, $valueOfStudent);
    }

    /**
     * The import stores a missing gender as another one.
     */
    private function formatGender(Gender $gender): string|null {
        return $gender === Gender::Other ? null : $gender->trans($this->translator);
    }

    private function formatDate(DateTime $date): string {
        return $date->format('d.m.Y');
    }

    private function formatNumber(int|null $number): string|null {
        return $number === null ? null : (string)$number;
    }

    /**
     * A distance of 0 means that the school has not confirmed one.
     */
    private function formatDistance(float $distance): string|null {
        return $distance > 0 ? sprintf('%s km', str_replace('.', ',', (string)$distance)) : null;
    }

    private function formatSchool(School|null $school): string|null {
        return $school === null ? null : sprintf('%s (%d)', $school->getName(), $school->getSchoolNumber());
    }
}
