<?php

namespace App\Tests\Functional\Order;

use App\Entity\PaymentInterval;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The bus company assigns customer ID and payment interval after the parents have ordered. Orders lacking them get them
 * from the student.
 */
class CustomerDataTest extends FunctionalTestCase {

    use ClockSensitiveTrait;

    protected function setUp(): void {
        parent::setUp();
        self::mockTime('2026-12-22 12:00');
        $this->login('admin@example.com');
    }

    public function testImportFillsOrdersFromCurrentSchoolYearOn(): void {
        $this->clearPaymentIntervalOfStudent();
        $ids = array_map(fn(int $schoolYear): int => $this->createOrder('90001', null, schoolYear: $schoolYear)->getId(), [ 2025, 2026, 2027 ]);
        $sibling = $this->createOrder('90002', null)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET updated_at = NULL, updated_by = NULL');
        $this->em()->clear();
        $before = $this->fetchOrderRow($ids[1]);

        $this->import('K-4711', 'T0M');

        $this->assertSame([ null, 'K-4711', 'K-4711' ], array_map(fn(int $id): string|null => $this->fetchOrderRow($id)['bus_company_customer_id'], $ids));
        $this->assertSame([ null, 'monatlich', 'monatlich' ], array_map($this->fetchPaymentInterval(...), $ids));
        $this->assertNull($this->fetchOrderRow($sibling)['bus_company_customer_id']);

        $after = $this->fetchOrderRow($ids[1]);
        $changed = array_keys(array_filter($after, fn(mixed $value, string $column): bool => $value !== $before[$column], ARRAY_FILTER_USE_BOTH));
        sort($changed);
        $this->assertSame([ 'bus_company_customer_id', 'payment_interval_id', 'updated_at', 'updated_by' ], $changed);
        $this->assertSame('admin@example.com', $after['updated_by']);
        $this->assertSame(1, $this->countRecordedChanges($ids[1]));
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function correctedSchoolYears(): iterable {
        yield 'current school year' => [ 2026, 'K-4711' ];
        yield 'earlier school year' => [ 2024, null ];
    }

    /**
     * An order which gets into the current school year by a correction needs the data like any other order of it.
     */
    #[DataProvider('correctedSchoolYears')]
    public function testOrderIsFilledWhenSchoolYearIsCorrected(int $schoolYear, string|null $expected): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        $this->findStudent('90001')->setBusCompanyCustomerId('K-4711');
        $this->em()->flush();

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[schoolYear]' => (string)$schoolYear ]));

        self::assertResponseRedirects();
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $schoolYear, $expected ], [ $row['school_year'], $row['bus_company_customer_id'] ]);
    }

    public function testValuesOfOrderStay(): void {
        $order = $this->createOrder('90001', null);
        $yearly = new PaymentInterval();
        $yearly->name = 'jährlich';
        $this->em()->persist($yearly);
        $id = $order->setBusCompanyCustomerId('K-1')->setPaymentInterval($yearly)->getId();
        $this->em()->flush();
        $before = $this->fetchOrderRow($id);

        $this->import('K-4711', 'T0M');

        $this->assertSame($before, $this->fetchOrderRow($id));
        $this->assertSame('K-4711', $this->findStudent('90001')->getBusCompanyCustomerId());
    }

    public function testListWithoutCustomerIdKeepsOrder(): void {
        $id = $this->createOrder('90001', null)->getId();
        $before = $this->fetchOrderRow($id);

        $this->import('', 'unbekannt');

        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    public function testCustomerIdEnteredBySchoolFillsOrder(): void {
        $id = $this->createOrder('90001', null)->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));
        $this->client->submit($crawler->filter('form[name="Student"]')->form([ 'Student[busCompanyCustomerId]' => 'K-4711' ]));

        self::assertResponseRedirects();
        $this->em()->clear();
        $this->assertSame('K-4711', $this->fetchOrderRow($id)['bus_company_customer_id']);
        $this->assertSame(1, $this->countRecordedChanges($id));
    }

    public function testPaymentIntervalChosenBySchoolFillsOrder(): void {
        $paymentInterval = $this->em()->getRepository(PaymentInterval::class)->findOneBy([ 'name' => 'monatlich' ])->getId();
        $this->clearPaymentIntervalOfStudent();
        $id = $this->createOrder('90001', null)->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));
        $this->client->submit($crawler->filter('form[name="Student"]')->form([ 'Student[paymentInterval]' => (string)$paymentInterval ]));

        self::assertResponseRedirects();
        $this->em()->clear();
        $this->assertSame('monatlich', $this->fetchPaymentInterval($id));
    }

    private function clearPaymentIntervalOfStudent(): void {
        $this->findStudent('90001')->setPaymentInterval(null);
        $this->em()->flush();
    }

    private function import(string $customerId, string $ticketId): void {
        $path = tempnam(sys_get_temp_dir(), 'import');
        file_put_contents($path, sprintf("Externe_Nr;Kundennummer;Produkt1\n90001;%s;%s\n", $customerId, $ticketId));

        $crawler = $this->client->request('GET', '/admin/student/import/buscompany');
        $form = $crawler->filter('form[name="import_bus_company_data_request"]')->form();
        $form['import_bus_company_data_request[csv]']->upload($path);
        $this->client->submit($form);
        unlink($path);

        self::assertResponseRedirects();
        $this->em()->clear();
    }

    private function fetchPaymentInterval(int $id): string|null {
        return $this->em()->getConnection()->fetchOne('SELECT p.name FROM `order` o LEFT JOIN payment_interval p ON p.id = o.payment_interval_id WHERE o.id = ?', [ $id ]);
    }

    private function countRecordedChanges(int $id): int {
        return (int)$this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM order_audit WHERE object_id = ? AND type = \'update\'', [ $id ]);
    }
}
