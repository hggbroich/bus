<?php

namespace App\Tests\Functional\Api;

use App\Audit\AuditSecurityProvider;
use App\Entity\FareLevel;
use App\Entity\Order;
use App\Entity\Ticket;
use PHPUnit\Framework\Attributes\DataProvider;

class CreateOrderTest extends CreateApiTestCase {

    private const array Account = [
        'depositorFirstname' => 'Erika',
        'depositorLastname' => 'Mustermann',
        'depositorBirthday' => '1980-01-01',
        'depositorStreet' => 'Lindenweg',
        'depositorHouseNumber' => '4',
        'depositorPlz' => 52146,
        'depositorCity' => 'Würselen',
        'depositorCountryIsoCode' => 'DE',
        'depositorPhoneNumber' => '02405 1234567',
        'depositorEmail' => 'erika@example.com',
        'iban' => self::IBAN
    ];

    private const array Lena = [ 'firstname' => 'Lena', 'lastname' => 'Mustermann', 'birthday' => '2014-07-08', 'studentAtSchoolExternalId' => '90002' ];

    /**
     * Data not sent come from the student. The window for orders of the parents does not apply to the school.
     */
    public function testOrderIsCreated(): void {
        $this->post('/api/orders', [
            ...$this->requiredFields(),
            ...self::Account,
            'busCompanyCustomerId' => 'K-4711',
            'siblings' => [ self::Lena ]
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $order = $this->responseJson();
        $this->assertSameJson($this->requestApi(sprintf('/api/orders/%d', $order['id'])), $order);
        $this->assertSame(
            [ 2026, '90001', 'Erik', 'Lindenweg', 'S1', 990002, 5.1, 6.2, 'K-4711', '1. Kind', 'Lena', 'Erika', '+4924051234567', 'api@example.com', AuditSecurityProvider::Api, AuditSecurityProvider::Api ],
            [ $order['schoolYear'], $order['student']['externalId'], $order['firstname'], $order['street'], $order['stop']['externalId'], $order['publicSchool']['schoolNumber'],
              $order['confirmedDistanceToSchool'], $order['confirmedDistanceToPublicSchool'], $order['busCompanyCustomerId'], $order['ticket']['name'],
              $order['siblings'][0]['firstname'], $order['depositorFirstname'], $order['depositorPhoneNumber'], $order['createdBy'], $order['createdVia'], $order['accountChangedVia'] ]
        );
        $this->assertSame(self::IBAN, $this->decrypt($this->fetchOrderRow($order['id'])['encrypted_iban']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable {
        yield 'former order of the student' => [ '90001' ];
        yield 'order of the sibling' => [ '90002' ];
    }

    /**
     * The portal returns the IBAN encrypted only, so the school refers to the order with the account. Nobody changes the
     * account by that, so its last change stays.
     */
    #[DataProvider('sources')]
    public function testAccountIsTakenFromOtherOrder(string $externalId): void {
        $source = $this->createOrder($externalId, null, schoolYear: 2025)->getId();

        $this->post('/api/orders', [ ...$this->requiredFields(), 'siblings' => [ self::Lena ], 'accountFromOrderId' => $source ]);

        self::assertResponseStatusCodeSame(201);
        $order = $this->fetchOrderRow($this->responseJson()['id']);
        $this->assertSame(self::IBAN, $this->decrypt($order['encrypted_iban']));
        $sourceRow = $this->fetchOrderRow($source);

        foreach([ 'iban', 'depositor_firstname', 'depositor_city', 'account_changed_at', 'account_changed_via', 'account_changed_by' ] as $column) {
            $this->assertSame($sourceRow[$column], $order[$column]);
        }
    }

    public function testAccountOfStrangerIsRejected(): void {
        $source = $this->createOrder('90002', null, schoolYear: 2025)->getId();

        $this->post('/api/orders', [ ...$this->requiredFields(), 'accountFromOrderId' => $source ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'accountFromOrderId' ], $this->violatedFields());
        $this->assertSame(1, $this->countOrders());
    }

    public function testAccountIsEitherSentOrTaken(): void {
        $source = $this->createOrder('90001', null, schoolYear: 2025)->getId();

        $this->post('/api/orders', [ ...$this->requiredFields(), 'accountFromOrderId' => $source, 'iban' => self::IBAN ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'iban' ], $this->violatedFields());

        $this->post('/api/orders', [ ...$this->requiredFields(), 'iban' => self::IBAN ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertSame(array_values(array_diff(array_keys(self::Account), [ 'iban' ])), $this->violatedFields());
    }

    public function testMissingFieldsAreNamed(): void {
        $this->post('/api/orders', [ ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'studentExternalId', 'schoolYear', 'ticketId', 'fareLevelId', 'siblings', ...array_keys(self::Account) ], $this->violatedFields());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function faultyValues(): iterable {
        yield 'unknown student' => [ [ 'studentExternalId' => '99999' ], 'studentExternalId' ];
        yield 'school year of the wrong form' => [ [ 'schoolYear' => 26 ], 'schoolYear' ];
        yield 'unknown ticket' => [ [ 'ticketId' => 999999 ], 'ticketId' ];
        yield 'invalid IBAN' => [ [ 'iban' => 'DE00' ], 'iban' ];
        yield 'invalid birthday' => [ [ 'depositorBirthday' => '1980-02-30' ], 'depositorBirthday' ];
        yield 'student as sibling' => [ [ 'siblings' => [ [ 'firstname' => 'Erik', 'lastname' => 'Mustermann', 'birthday' => '2012-03-04', 'studentAtSchoolExternalId' => '90001' ] ] ], 'siblings[0].studentAtSchoolExternalId' ];
        yield 'unknown order' => [ [ 'accountFromOrderId' => 999999, ...array_fill_keys(array_keys(self::Account), null) ], 'accountFromOrderId' ];
        yield 'unknown field' => [ [ 'sgb12' => true ], 'sgb12' ];
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(array $values, string $field): void {
        $body = array_filter([ ...$this->requiredFields(), ...self::Account, ...$values ], fn(mixed $value): bool => $value !== null);

        $this->post('/api/orders', $body);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ $field ], array_values(array_unique($this->violatedFields())));
        $this->assertSame(0, $this->countOrders());
    }

    /**
     * Parents may have ordered in the meantime. The school learns which order it must compare with its own.
     */
    public function testExistingOrderIsNamed(): void {
        $existing = $this->createOrder('90001', null)->getId();

        $this->post('/api/orders', [ ...$this->requiredFields(), ...self::Account ]);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame($existing, $this->responseJson()['orderId']);
        $this->assertSame(1, $this->countOrders());
    }

    public function testTokenNeedsRightToCreate(): void {
        $this->post('/api/orders', [ ...$this->requiredFields(), ...self::Account ], self::WRITE_TOKEN);

        self::assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countOrders());
    }

    /**
     * @return array<string, mixed>
     */
    private function requiredFields(): array {
        return [
            'studentExternalId' => '90001',
            'schoolYear' => 2026,
            'ticketId' => $this->em()->getRepository(Ticket::class)->findOneBy([ 'name' => '1. Kind' ])->getId(),
            'fareLevelId' => $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Würselen' ])->getId(),
            'siblings' => [ ]
        ];
    }

    private function countOrders(): int {
        return $this->em()->getRepository(Order::class)->count();
    }
}
