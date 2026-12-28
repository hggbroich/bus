<?php

namespace App\Tests\Functional\Api;

use App\Audit\AuditSecurityProvider;
use App\Entity\City;
use App\Entity\Country;
use App\Entity\Street;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The school changes the account holder of an order. Only fields sent change, and they are checked as in the form of
 * the parents.
 */
class PatchOrderAccountTest extends WriteApiTestCase {

    private const string EarlierChange = '2025-09-01 08:00:00';

    public function testAccountHolderIsChanged(): void {
        $id = $this->createOrder()->getId();
        $austria = $this->addCountry('AT', 'Österreich');

        $this->patch($id, [
            'checksum' => $this->readChecksum(),
            'depositorFirstname' => 'Max',
            'depositorLastname' => 'Muster',
            'depositorBirthday' => '1975-05-06',
            'depositorStreet' => 'Lindenweg',
            'depositorHouseNumber' => '7a',
            'depositorPlz' => 52477,
            'depositorCity' => 'Alsdorf',
            'depositorCountryIsoCode' => 'AT',
            'depositorPhoneNumber' => '02404 9876543',
            'depositorEmail' => 'max@example.com'
        ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ 'Max', 'Muster', '1975-05-06', 'Lindenweg', '7a', 52477, 'Alsdorf', $austria, '+4924049876543', 'max@example.com' ], [
            $row['depositor_firstname'], $row['depositor_lastname'], $row['depositor_birthday'], $row['depositor_street'],
            $row['depositor_house_number'], $row['depositor_plz'], $row['depositor_city'], $row['depositor_country_id'],
            $row['depositor_phone_number'], $row['depositor_email']
        ]);
    }

    public function testIbanIsEncrypted(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'iban' => " de02\u{00A0}1203\u{202F}0000 0000 2020 51 " ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($row['encrypted_iban']));
        $this->assertSame(self::OTHER_IBAN_PREVIEW, $row['iban']);
        $this->assertSame($row['encrypted_iban'], $this->responseJson()['encryptedIban']);
        $this->assertSame(AuditSecurityProvider::Api, $row['account_changed_via']);
    }

    /**
     * The portal cannot decrypt the IBAN to compare it, so an IBAN sent counts as a change of the account.
     */
    public function testSameIbanCountsAsChangeOfAccount(): void {
        $id = $this->createOrderChangedEarlier();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'iban' => self::IBAN ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame(AuditSecurityProvider::Api, $this->fetchOrderRow($id)['account_changed_via']);
    }

    public function testFaultyIbanIsNotRepeated(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'iban' => 'DE00370400440532013000' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringNotContainsString('0532013000', $this->client->getResponse()->getContent());
    }

    /**
     * The log is not encrypted, so it records a new IBAN by the last change of the account only.
     */
    public function testIbanIsNotRecorded(): void {
        $id = $this->createOrderChangedEarlier();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'iban' => self::OTHER_IBAN ]);

        self::assertResponseStatusCodeSame(200);
        $entries = $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM order_audit WHERE object_id = ? AND type = ?', [ (string)$id, 'update' ]);
        $this->assertCount(1, $entries);
        $diffs = json_decode($entries[0]['diffs'], true);
        $this->assertArrayHasKey('accountChangedAt', $diffs);
        $this->assertArrayNotHasKey('iban', $diffs);
        $this->assertArrayNotHasKey('encryptedIban', $diffs);

        $log = implode("\n", [ ...array_map('strval', $entries[0]), json_encode($diffs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ]);
        foreach([ substr(self::OTHER_IBAN, 4), self::OTHER_IBAN_PREVIEW, $this->fetchOrderRow($id)['encrypted_iban'] ] as $value) {
            $this->assertStringNotContainsString($value, $log);
        }
    }

    public function testResponseShowsChangedOrderAsRead(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorFirstname' => 'Max' ]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->responseJson();
        $this->em()->clear();
        $this->assertSameJson($this->requestApi('/api/orders?start=2000-01-01&end=2100-12-31')[0], $response);
        $this->assertSame('Max', $response['depositorFirstname']);
    }

    public function testFieldsNotSentStay(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorHouseNumber' => '7' ]);

        self::assertResponseStatusCodeSame(200);
        $after = $this->fetchOrderRow($id);
        $this->assertSame('7', $after['depositor_house_number']);
        unset($before['depositor_house_number'], $before['updated_at'], $before['updated_by'], $before['account_changed_at'], $before['account_changed_via'], $before['account_changed_by']);
        $this->assertSame($before, array_intersect_key($after, $before));
    }

    public function testChangeIsRecordedAsChangeOfAccountByApi(): void {
        $id = $this->createOrderChangedEarlier();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorEmail' => 'max@example.com' ]);

        self::assertResponseStatusCodeSame(200);
        $row = $this->fetchOrderRow($id);
        $this->assertSame(date('Y-m-d'), substr($row['account_changed_at'], 0, 10));
        $this->assertSame(AuditSecurityProvider::Api, $row['account_changed_via']);
        $this->assertSame('api@example.com', $row['account_changed_by']);
    }

    public function testSameValuesChangeNothing(): void {
        $id = $this->createOrderChangedEarlier();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [
            'checksum' => $this->readChecksum(),
            'depositorFirstname' => 'Erika',
            'depositorBirthday' => '1980-01-01',
            'depositorPlz' => 52146,
            'depositorCountryIsoCode' => 'DE',
            'depositorPhoneNumber' => '02405 1234567'
        ]);

        self::assertResponseStatusCodeSame(200);
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    /**
     * The address of the account holder has nothing to do with the ticket and the fare level.
     */
    public function testTicketAndFareLevelStay(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorPlz' => 52477, 'depositorCity' => 'Alsdorf' ]);

        self::assertResponseStatusCodeSame(200);
        $after = $this->fetchOrderRow($id);
        $this->assertSame([ $before['ticket_id'], $before['fare_level_id'] ], [ $after['ticket_id'], $after['fare_level_id'] ]);
    }

    /**
     * The order keeps the parents who placed it, so their next order takes the account the school changed.
     */
    public function testNextOrderOfParentsTakesChangedAccount(): void {
        $id = $this->createOrder('90001', null)->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorFirstname' => 'Max' ]);
        self::assertResponseStatusCodeSame(200);

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90002')->getUuid()));
        self::assertResponseIsSuccessful();
        $this->assertSame('Max', $crawler->filter('input[name="order[depositorFirstname]"]')->attr('value'));
    }

    public static function faultyValues(): array {
        return [
            'empty name' => [ 'depositorFirstname', '' ],
            'name of spaces only' => [ 'depositorLastname', '   ' ],
            'name of no-break spaces only' => [ 'depositorFirstname', "\u{00A0}\u{200B}" ],
            'name longer than the column' => [ 'depositorLastname', str_repeat('a', 256) ],
            'name of wrong type' => [ 'depositorFirstname', null ],
            'date of another format' => [ 'depositorBirthday', '01.01.1980' ],
            'date with time' => [ 'depositorBirthday', '1980-01-01T00:00:00+01:00' ],
            'date without leading zeros' => [ 'depositorBirthday', '1980-1-1' ],
            'empty date' => [ 'depositorBirthday', '' ],
            'date that does not exist' => [ 'depositorBirthday', '1980-02-30' ],
            'minor' => [ 'depositorBirthday', '2012-03-04' ],
            'birthday after the effective date' => [ 'depositorBirthday', '2090-01-01' ],
            'unknown street' => [ 'depositorStreet', 'Unbekannter Weg' ],
            'postal code outside the area' => [ 'depositorPlz', 10115 ],
            'postal code as text' => [ 'depositorPlz', '52146' ],
            'negative postal code' => [ 'depositorPlz', -52146 ],
            'unknown country' => [ 'depositorCountryIsoCode', 'XX' ],
            'invalid phone number' => [ 'depositorPhoneNumber', '123' ],
            'invalid email' => [ 'depositorEmail', 'erika.example.com' ],
            'empty IBAN' => [ 'iban', '' ],
            'invalid IBAN' => [ 'iban', 'DE00370400440532013000' ],
            'preview of IBAN' => [ 'iban', self::IBAN_PREVIEW ]
        ];
    }

    public static function faultyValuesOfRightType(): array {
        return array_diff_key(self::faultyValues(), array_flip([ 'name of wrong type', 'postal code as text' ]));
    }

    #[DataProvider('faultyValues')]
    public function testFaultyValueIsRejected(string $field, mixed $value): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), $field => $value ]);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame([ $field ], array_values(array_unique($this->violatedFields())));
        $this->assertNotContains(null, array_column($this->responseJson()['violations'], 'code'), 'Each violation has a code.');
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    public function testMessagesAreGerman(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorBirthday' => '2012-03-04', 'depositorCountryIsoCode' => 'XX' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([
            'Dieses Land kennt das Portal nicht.',
            'Kontoinhaber muss zum Stichtag 01.08.2026 volljährig sein.'
        ], array_column($this->responseJson()['violations'], 'message'));
    }

    public function testAllFaultyFieldsAreListed(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorFirstname' => '', 'depositorBirthday' => '01.01.1980', 'depositorEmail' => 'erika.example.com', 'depositorHouseNumber' => '7' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'depositorBirthday', 'depositorFirstname', 'depositorEmail' ], $this->violatedFields());
        $this->assertSame('4', $this->fetchOrderRow($id)['depositor_house_number']);
    }

    /**
     * Data the school leaves alone is not checked, so an earlier input that is no longer accepted does not stop it.
     */
    public function testFaultyDataNotSentDoesNotStopChange(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_street = ? WHERE id = ?', [ 'Unbekannter Weg', $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorEmail' => 'max@example.com' ]);

        self::assertResponseStatusCodeSame(200);
    }

    public function testStreetIsCheckedAgainstNewPostalCode(): void {
        $id = $this->createOrder()->getId();
        $this->addStreet('Kaiserstraße', 52146);
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_street = ? WHERE id = ?', [ 'Kaiserstraße', $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorPlz' => 52477, 'depositorCity' => 'Alsdorf' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'depositorStreet' ], $this->violatedFields());
    }

    /**
     * A new postal code alone would leave the city of the former one.
     */
    public function testNewPostalCodeNeedsItsCity(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorPlz' => 52477 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'depositorCity' ], $this->violatedFields());
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    public function testPostalCodeIsCheckedAgainstNewCountry(): void {
        $id = $this->createOrder()->getId();
        $austria = $this->addCountry('AT', 'Österreich');
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_plz = ?, depositor_country_id = ? WHERE id = ?', [ 1010, $austria, $id ]);
        $this->em()->clear();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorCountryIsoCode' => 'DE' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'depositorPlz' ], $this->violatedFields());
    }

    /**
     * An outdated order must be read again anyway, so the values sent are checked only for a current one. Only the
     * types of the fields come first, as the request cannot be read without them.
     */
    #[DataProvider('faultyValuesOfRightType')]
    public function testChecksumIsComparedBeforeValues(string $field, mixed $value): void {
        $id = $this->createOrder()->getId();
        $checksum = $this->readChecksum();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_city = ? WHERE id = ?', [ 'Alsdorf', $id ]);

        $this->patch($id, [ 'checksum' => $checksum, $field => $value ]);

        self::assertResponseStatusCodeSame(412);
    }

    /**
     * The column holds no larger number. Only German postal codes are checked against the area.
     */
    public function testPostalCodeOfOtherCountryIsLimited(): void {
        $id = $this->createOrder()->getId();
        $this->addCountry('AT', 'Österreich');

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorCountryIsoCode' => 'AT', 'depositorPlz' => 2147483648 ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([ 'depositorPlz' ], $this->violatedFields());
    }

    /**
     * Each violation names the rule it breaks, so the school can tell them apart without reading the message.
     */
    public function testEachViolationHasCode(): void {
        $id = $this->createOrder()->getId();

        $this->patch($id, [ 'checksum' => $this->readChecksum(), 'depositorFirstname' => '', 'depositorBirthday' => '01.01.1980', 'depositorCountryIsoCode' => 'XX' ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            [ Date::INVALID_FORMAT_ERROR, Choice::NO_SUCH_CHOICE_ERROR, NotBlank::IS_BLANK_ERROR ],
            array_column($this->responseJson()['violations'], 'code')
        );
    }

    private function createOrderChangedEarlier(): int {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement(
            'UPDATE `order` SET account_changed_at = ?, account_changed_via = ?, account_changed_by = ? WHERE id = ?',
            [ self::EarlierChange, AuditSecurityProvider::Parents, 'eltern@example.com', $id ]
        );
        $this->em()->clear();

        return $id;
    }

    private function addCountry(string $isoCode, string $name): int {
        $country = new Country()->setIsoCode($isoCode)->setName($name);
        $this->em()->persist($country);
        $this->em()->flush();

        return $country->getId();
    }

    private function addStreet(string $name, int $plz): void {
        $this->em()->persist(new Street()->setCity($this->em()->getRepository(City::class)->findOneBy([ 'plz' => $plz ]))->setName($name));
        $this->em()->flush();
    }
}
