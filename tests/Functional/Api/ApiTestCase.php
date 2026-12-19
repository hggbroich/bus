<?php

namespace App\Tests\Functional\Api;

use App\Api\Checksum;
use App\Entity\Order;
use App\Entity\PaymentInterval;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Student;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;

abstract class ApiTestCase extends FunctionalTestCase {

    /**
     * @return array<mixed>
     */
    protected function requestApi(string $uri): array {
        $this->client->request('GET', $uri, server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::API_TOKEN) ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The order of fields within an object has no meaning in JSON, whereas their types do.
     */
    protected function assertSameJson(array $expected, array $actual): void {
        $this->assertSame($this->sortFields($expected), $this->sortFields($actual));
    }

    private function sortFields(array $data): array {
        if(!array_is_list($data)) {
            ksort($data);
        }

        return array_map(fn(mixed $value): mixed => is_array($value) ? $this->sortFields($value) : $value, $data);
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedStudent(Student $student): array {
        return [
            'id' => $student->getId(),
            'uuid' => $student->getUuid(),
            'externalId' => $student->getExternalId(),
            'status' => '2',
            'firstname' => $student->getFirstname(),
            'lastname' => 'Mustermann',
            'email' => $student->getEmail(),
            'grade' => '07A',
            'birthday' => $this->expectedDate($student->getBirthday()->format('Y-m-d')),
            'gender' => $student->getGender()->value,
            'street' => 'Lindenweg',
            'houseNumber' => '4',
            'plz' => 52146,
            'city' => 'Würselen',
            'entranceDate' => $this->expectedDate('2022-08-01'),
            'leaveDate' => null,
            'busCompanyCustomerId' => null,
            'paymentInterval' => $this->expectedPaymentInterval($student->getPaymentInterval()),
            'sgb12' => false,
            'stop' => $this->expectedStop($student->getStop()),
            'publicSchool' => $this->expectedSchool($student->getPublicSchool()),
            'distanceToPublicSchool' => 6.2,
            'confirmedDistanceToPublicSchool' => 6.2,
            'distanceToPublicSchoolConfirmed' => true,
            'distanceToSchool' => 5.1,
            'confirmedDistanceToSchool' => 5.1,
            'distanceToSchoolConfirmed' => true,
            'createdAt' => $this->expectedDate($student->getCreatedAt()->format('Y-m-d H:i:s')),
            'createdBy' => 'tests',
            'updatedAt' => $this->expectedDate($student->getUpdatedAt()->format('Y-m-d H:i:s')),
            'updatedBy' => null,
            'checksum' => $this->checksum($student)
        ];
    }

    protected function checksum(Order|Student $entity): string {
        $checksum = self::getContainer()->get(Checksum::class);

        return $entity instanceof Order ? $checksum->forOrder($entity) : $checksum->forStudent($entity);
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedSchool(School $school): array {
        return [
            'id' => $school->getId(),
            'uuid' => $school->getUuid(),
            'schoolNumber' => 990002,
            'name' => 'Testgymnasium Alsdorf',
            'address' => 'Schulstraße 2',
            'plz' => 52477,
            'city' => 'Alsdorf'
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedPaymentInterval(PaymentInterval $paymentInterval): array {
        return [
            'id' => $paymentInterval->getId(),
            'uuid' => $paymentInterval->getUuid(),
            'name' => 'monatlich'
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function expectedStop(Stop $stop): array {
        return [
            'id' => $stop->getId(),
            'uuid' => $stop->getUuid(),
            'externalId' => 'S1',
            'name' => 'Würselen Markt',
            'latitude' => 50.81,
            'longitude' => 6.13
        ];
    }

    protected function expectedDate(string $date): string {
        return new DateTime($date)->format('Y-m-d\TH:i:sP');
    }
}
