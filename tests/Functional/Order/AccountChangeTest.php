<?php

namespace App\Tests\Functional\Order;

use App\Audit\AuditSecurityProvider;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Each order keeps when, where and by whom its account was changed last. Only the account holder and the IBAN count.
 */
class AccountChangeTest extends FunctionalTestCase {

    private const string EarlierChange = '2025-09-01 08:00:00';

    public function testChangeOfAccountHolderByParentsIsRecorded(): void {
        $id = $this->createOrderChangedEarlier();

        $this->submitEditForm($id, [ 'order[depositorLastname]' => 'Musterfrau' ]);

        $this->assertAccountChanged($id, AuditSecurityProvider::Parents, 'eltern@example.com');
    }

    public function testNewIbanByParentsIsRecorded(): void {
        $id = $this->createOrderChangedEarlier();

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);

        $this->assertAccountChanged($id, AuditSecurityProvider::Parents, 'eltern@example.com');
    }

    public function testChangeOfAccountInAdminAreaIsRecorded(): void {
        $id = $this->createOrderChangedEarlier();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[iban]' => self::OTHER_IBAN ]));
        self::assertResponseRedirects();

        $this->assertAccountChanged($id, AuditSecurityProvider::Admin, 'admin@example.com');
    }

    /**
     * The address of the student is copied from the profile when editing, which is no change of the account.
     */
    public function testChangeOfOtherDataKeepsLastChangeOfAccount(): void {
        $id = $this->createOrderChangedEarlier();
        $this->em()->getConnection()->executeStatement('UPDATE student SET house_number = ? WHERE external_id = ?', [ '5', '90001' ]);

        $this->submitEditForm($id, [ ]);

        $row = $this->fetchOrderRow($id);
        $this->assertSame('5', $row['house_number']);
        $this->assertSame(self::EarlierChange, $row['account_changed_at']);
        $this->assertSame(AuditSecurityProvider::Parents, $row['account_changed_via']);
    }

    public function testNewOrderRecordsAccount(): void {
        $row = $this->fetchOrderRow($this->createOrder()->getId());

        $this->assertNotNull($row['account_changed_at']);
        $this->assertSame(AuditSecurityProvider::Console, $row['account_changed_via']);
        $this->assertNull($row['account_changed_by']);
    }

    public function testLastChangeOfAccountIsShownInAdminArea(): void {
        $id = $this->createOrderChangedEarlier();

        $this->login('admin@example.com');
        $this->client->request('GET', sprintf('/admin/order/%d', $id));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Konto zuletzt geändert über');
        self::assertSelectorTextContains('body', 'Elternseiten');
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

    private function assertAccountChanged(int $id, string $via, string $by): void {
        $row = $this->fetchOrderRow($id);

        $this->assertNotSame(self::EarlierChange, $row['account_changed_at']);
        $this->assertSame(date('Y-m-d'), substr($row['account_changed_at'], 0, 10));
        $this->assertSame($via, $row['account_changed_via']);
        $this->assertSame($by, $row['account_changed_by']);
    }

    /**
     * @param array<string, string> $values
     */
    private function submitEditForm(int $id, array $values): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $this->fetchOrderRow($id)['uuid']));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form($values);
        $form['order[siblings][0][confirm]']->tick();
        $form['order[confirm]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();
    }
}
