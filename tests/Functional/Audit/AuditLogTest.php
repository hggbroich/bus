<?php

namespace App\Tests\Functional\Audit;

use App\Entity\Order;
use App\Tests\Functional\FunctionalTestCase;

class AuditLogTest extends FunctionalTestCase {

    public function testChangeOfOrderIsRecorded(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[depositorPhoneNumber]' => '02405 7654321' ]);
        self::assertResponseRedirects();

        $entry = $this->fetchAuditRows('order_audit', $id, 'update')[0];
        $diffs = json_decode($entry['diffs'], true);
        $this->assertSame('+4924057654321', $diffs['depositorPhoneNumber']['new']);
        $this->assertSame('eltern@example.com', $entry['blame_user']);
    }

    /**
     * The entry of a deleted order names the child, as it keeps no other data of the order.
     */
    public function testDeletedOrderIsRecordedWithChild(): void {
        $id = $this->createOrder()->getId();

        $this->em()->remove($this->em()->find(Order::class, $id));
        $this->em()->flush();

        $diffs = json_decode($this->fetchAuditRows('order_audit', $id, 'remove')[0]['diffs'], true);
        $this->assertSame('Mustermann, Erik', $diffs['label']);
    }

    public function testChangeOfSiblingIsRecorded(): void {
        $id = $this->createOrder()->getId();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[siblings][0][firstname]' => 'Lena Marie' ]));
        self::assertResponseRedirects();

        $siblingId = $this->em()->getConnection()->fetchOne('SELECT id FROM student_sibling WHERE order_id = ?', [ $id ]);
        $entry = $this->fetchAuditRows('student_sibling_audit', $siblingId, 'update')[0];
        $this->assertSame('Lena Marie', json_decode($entry['diffs'], true)['firstname']['new']);
        $this->assertSame('admin@example.com', $entry['blame_user']);
    }

    /**
     * The log is not encrypted, so it must contain neither the IBAN nor its preview nor its encrypted form.
     */
    public function testIbanIsNeverRecorded(): void {
        $id = $this->createOrder()->getId();
        $encryptedIbans = [ $this->fetchOrderRow($id)['encrypted_iban'] ];

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);
        self::assertResponseRedirects();
        $encryptedIbans[] = $this->fetchOrderRow($id)['encrypted_iban'];

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[iban]' => self::IBAN ]));
        self::assertResponseRedirects();
        $encryptedIbans[] = $this->fetchOrderRow($id)['encrypted_iban'];

        $this->assertCount(1, $this->fetchAuditRows('order_audit', $id, 'insert'));
        $this->assertCount(2, $this->fetchAuditRows('order_audit', $id, 'update'));

        $log = $this->fetchWholeLog();
        foreach([ self::IBAN, self::OTHER_IBAN ] as $iban) {
            $this->assertStringNotContainsString(substr($iban, 4), $log);
        }
        foreach([ self::IBAN_PREVIEW, self::OTHER_IBAN_PREVIEW, ...$encryptedIbans ] as $value) {
            $this->assertStringNotContainsString(json_encode($value), $log);
        }
        $this->assertStringNotContainsString('"iban"', $log);
        $this->assertStringNotContainsString('"encryptedIban"', $log);
    }

    public function testApiTokenIsNeverRecorded(): void {
        $this->assertStringNotContainsString(self::API_TOKEN, $this->fetchWholeLog());
        $this->assertStringNotContainsString(hash('sha256', self::API_TOKEN), $this->fetchWholeLog());
        $this->assertNotEmpty($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM api_access_token_audit'), 'The token itself is recorded.');
    }

    public function testEntriesAreShown(): void {
        $id = $this->createOrder()->getId();
        $this->submitEditForm($id, [ 'order[depositorPhoneNumber]' => '02405 7654321' ]);

        $this->login('admin@example.com');
        $this->client->request('GET', sprintf('/admin/audit/App-Entity-Order/%d', $id));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '+4924057654321');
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
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAuditRows(string $table, int|string $objectId, string|null $type = null): array {
        $rows = $this->em()->getConnection()->fetchAllAssociative(sprintf('SELECT * FROM `%s` WHERE object_id = ? ORDER BY id DESC', $table), [ (string)$objectId ]);

        return array_values(array_filter($rows, fn(array $row): bool => $type === null || $row['type'] === $type));
    }

    private function fetchWholeLog(): string {
        $connection = $this->em()->getConnection();
        $log = '';

        foreach($connection->fetchFirstColumn("SHOW TABLES LIKE '%\\_audit'") as $table) {
            $log .= json_encode($connection->fetchAllAssociative(sprintf('SELECT * FROM `%s`', $table)));
        }

        return $log;
    }
}
