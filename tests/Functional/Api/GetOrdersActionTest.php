<?php

namespace App\Tests\Functional\Api;

use App\Audit\AuditSecurityProvider;
use App\Entity\Country;
use App\Entity\FareLevel;
use App\Entity\Order;
use App\Entity\Ticket;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Other applications read this response. Names, types and formats of all fields are part of the contract.
 */
class GetOrdersActionTest extends ApiTestCase {

    public function testRequestWithoutTokenIsRejected(): void {
        $this->client->request('GET', '/api/orders?start=2026-01-01&end=2026-12-31');
        self::assertResponseStatusCodeSame(401);
    }

    public function testRequestWithInvalidTokenIsRejected(): void {
        $this->client->request('GET', '/api/orders?start=2026-01-01&end=2026-12-31', server: [ 'HTTP_AUTHORIZATION' => 'Bearer invalid' ]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testResponse(): void {
        $id = $this->createOrder(createdAt: '2026-09-01 10:11:12')->getId();

        $response = $this->requestApi('/api/orders?start=2026-09-01&end=2026-09-30');

        $order = $this->em()->find(Order::class, $id);
        $sibling = $order->getSiblings()->first();
        $ticket = $this->em()->getRepository(Ticket::class)->findOneBy([ 'priority' => 0 ]);
        $fareLevel = $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Würselen' ]);
        $country = $this->em()->getRepository(Country::class)->findOneBy([ 'isoCode' => 'DE' ]);
        $student = $this->findStudent('90001');

        $this->assertSameJson([
            [
                'id' => $id,
                'uuid' => $order->getUuid(),
                'student' => $this->expectedStudent($student),
                'schoolYear' => 2026,
                'firstname' => 'Erik',
                'lastname' => 'Mustermann',
                'birthday' => $this->expectedDate('2012-03-04'),
                'gender' => 'm',
                'street' => 'Lindenweg',
                'houseNumber' => '4',
                'plz' => 52146,
                'city' => 'Würselen',
                'busCompanyCustomerId' => null,
                'paymentInterval' => $this->expectedPaymentInterval($student->getPaymentInterval()),
                'sgb12' => false,
                'stop' => $this->expectedStop($student->getStop()),
                'publicSchool' => $this->expectedSchool($student->getPublicSchool()),
                'confirmedDistanceToPublicSchool' => 6.2,
                'confirmedDistanceToSchool' => 5.1,
                'encryptedIban' => $this->fetchOrderRow($id)['encrypted_iban'],
                'depositorFirstname' => 'Erika',
                'depositorLastname' => 'Mustermann',
                'depositorBirthday' => $this->expectedDate('1980-01-01'),
                'depositorStreet' => 'Lindenweg',
                'depositorHouseNumber' => '4',
                'depositorPlz' => 52146,
                'depositorCity' => 'Würselen',
                'depositorCountry' => [
                    'id' => $country->getId(),
                    'uuid' => $country->getUuid(),
                    'name' => 'Deutschland',
                    'isoCode' => 'DE'
                ],
                'depositorPhoneNumber' => '+4924051234567',
                'depositorEmail' => 'erika@example.com',
                'ticket' => [
                    'id' => $ticket->getId(),
                    'uuid' => $ticket->getUuid(),
                    'name' => '1. Kind',
                    'description' => 'Ticket 1. Kind',
                    'priority' => 0,
                    'defaultExternalId' => 'T0'
                ],
                'fareLevel' => [
                    'id' => $fareLevel->getId(),
                    'uuid' => $fareLevel->getUuid(),
                    'name' => 'Preisstufe 1',
                    'city' => 'Würselen',
                    'level' => '1'
                ],
                'siblings' => [
                    [
                        'id' => $sibling->getId(),
                        'order' => $id,
                        'studentAtSchool' => $this->expectedStudent($this->findStudent('90002')),
                        'firstname' => 'Lena',
                        'lastname' => 'Mustermann',
                        'birthday' => $this->expectedDate('2014-07-08'),
                        'school' => null
                    ]
                ],
                'confirmations' => [ ],
                'isIncorrect' => false,
                'incorrect' => false,
                'lastCheckedAt' => null,
                'accountChangedAt' => $this->expectedDate($this->fetchOrderRow($id)['account_changed_at']),
                'accountChangedVia' => AuditSecurityProvider::Console,
                'accountChangedBy' => null,
                'continuedAt' => null,
                'createdAt' => $this->expectedDate('2026-09-01 10:11:12'),
                'createdBy' => 'eltern@example.com',
                'createdVia' => AuditSecurityProvider::Console,
                'excludedFromContinuation' => false,
                'updatedAt' => $this->expectedDate($this->fetchOrderRow($id)['updated_at']),
                'updatedBy' => null,
                'checksum' => $this->checksum($order)
            ]
        ], $response);
    }

    public function testEncryptedIbanCanBeDecrypted(): void {
        $this->createOrder(createdAt: '2026-09-01 10:11:12');

        $response = $this->requestApi('/api/orders?start=2026-09-01&end=2026-09-30');
        $this->assertSame(self::IBAN, $this->decrypt($response[0]['encryptedIban']));
    }

    public function testOnlyOrdersInRangeAreReturned(): void {
        $id = $this->createOrder(createdAt: '2026-09-01 10:11:12')->getId();

        $this->assertSame([ $id ], array_column($this->requestApi('/api/orders?start=2026-09-01&end=2026-09-02'), 'id'));
        $this->assertSame([ ], $this->requestApi('/api/orders?start=2026-09-02&end=2026-09-30'));
        $this->assertSame([ ], $this->requestApi('/api/orders?start=2026-08-01&end=2026-09-01'), 'The range ends at the beginning of the last day.');
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function invalidRanges(): iterable {
        yield 'no range' => [ '' ];
        yield 'no end' => [ '?start=2026-09-01' ];
        yield 'end before start' => [ '?start=2026-09-30&end=2026-09-01' ];
        yield 'invalid date' => [ '?start=gestern&end=2026-09-01' ];
    }

    #[DataProvider('invalidRanges')]
    public function testInvalidRangeIsRejected(string $query): void {
        $this->client->request('GET', '/api/orders' . $query, server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::API_TOKEN) ]);
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * Late orders of the current school year and orders for the next one are placed at the same time.
     */
    public function testOrdersOfSchoolYear(): void {
        $this->createOrder(schoolYear: 2025);
        $id = $this->createOrder()->getId();

        $this->assertSame([ $id ], array_column($this->requestApi('/api/orders?schoolYear=2026'), 'id'));
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function incompleteFilters(): iterable {
        yield 'no filter' => [ '' ];
        yield 'no end' => [ '?start=2026-01-01' ];
        yield 'range and school year' => [ '?start=2026-01-01&end=2026-12-31&schoolYear=2026' ];
        yield 'year with two digits' => [ '?schoolYear=26' ];
    }

    #[DataProvider('incompleteFilters')]
    public function testOrdersNeedOneFilter(string $query): void {
        $this->client->request('GET', '/api/orders' . $query, server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', self::API_TOKEN) ]);

        self::assertResponseStatusCodeSame(400);
    }
}
