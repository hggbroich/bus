<?php

namespace App\Tests\Functional\Audit;

use App\Audit\AuditSecurityProvider;
use App\Entity\Order;
use App\Order\Continuation\ContinueOrderMessage;
use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

class AuditLogTest extends FunctionalTestCase {

    public function testChangeOfOrderIsRecorded(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[depositorPhoneNumber]' => '02405 7654321' ]);
        self::assertResponseRedirects();

        $entry = $this->fetchAuditRows('order_audit', $id, 'update')[0];
        $diffs = json_decode($entry['diffs'], true);
        $this->assertSame('+4924057654321', $diffs['depositorPhoneNumber']['new']);
        $this->assertSame('eltern@example.com', $entry['blame_user']);
        $this->assertSame(AuditSecurityProvider::Parents, $entry['blame_user_firewall']);
    }

    /**
     * The entry of a deleted order names the child and the school year, as it keeps no other data of the order.
     */
    public function testDeletedOrderIsRecordedWithChildAndSchoolYear(): void {
        $id = $this->createOrder()->getId();

        $this->em()->remove($this->em()->find(Order::class, $id));
        $this->em()->flush();

        $diffs = json_decode($this->fetchAuditRows('order_audit', $id, 'remove')[0]['diffs'], true);
        $this->assertSame('Mustermann, Erik (2026/27)', $diffs['label']);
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
        $this->assertSame(AuditSecurityProvider::Admin, $entry['blame_user_firewall']);
    }

    /**
     * Continuing orders runs in the background, which is recorded with the name of the process.
     */
    public function testContinuedOrderIsRecordedWithNameOfProcess(): void {
        $id = $this->createOrder(createdAt: '-1 year', schoolYear: 2025)->getId();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new ContinueOrderMessage($id, [ ], 2026), [ new ReceivedStamp('async') ]));

        $newId = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Erik' ], [ 'id' => 'DESC' ])->getId();
        $this->assertNotSame($id, $newId);
        $this->assertSame('ContinueOrderMessage', $this->fetchAuditRows('order_audit', $newId, 'insert')[0]['blame_user_firewall']);
    }

    public function testChangeWithoutRequestIsRecordedAsConsole(): void {
        $student = $this->findStudent('90001');
        $student->setFirstname('Erich');
        $this->em()->flush();

        $this->assertSame(AuditSecurityProvider::Console, $this->fetchAuditRows('student_audit', $student->getId(), 'update')[0]['blame_user_firewall']);
    }

    public function testChangeThroughApiIsRecordedAsApi(): void {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/api/orders', server: [ 'REMOTE_ADDR' => '192.0.2.1' ]));

        $this->assertSame([ '192.0.2.1', AuditSecurityProvider::Api ], self::getContainer()->get(AuditSecurityProvider::class)());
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

        [ $fields, $values ] = $this->readWholeLog();
        $this->assertContains('depositorEmail', $fields, 'The log is read with its fields.');
        $this->assertNotContains('iban', $fields);
        $this->assertNotContains('encryptedIban', $fields);

        $values = implode("\n", $values);
        foreach([ self::IBAN, self::OTHER_IBAN ] as $iban) {
            $this->assertStringNotContainsString(substr($iban, 4), $values);
        }
        foreach([ self::IBAN_PREVIEW, self::OTHER_IBAN_PREVIEW, ...$encryptedIbans ] as $value) {
            $this->assertStringNotContainsString($value, $values);
        }
    }

    /**
     * A new IBAN is recorded by the last change of the account only.
     */
    public function testNewIbanIsRecordedAsChangeOfAccount(): void {
        $id = $this->createOrder()->getId();
        // The log leaves out values that stay the same, so the last change is moved before the one of this test.
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET account_changed_at = ? WHERE id = ?', [ '2025-09-01 08:00:00', $id ]);
        $this->em()->clear();

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);
        self::assertResponseRedirects();

        $diffs = json_decode($this->fetchAuditRows('order_audit', $id, 'update')[0]['diffs'], true);
        $this->assertArrayHasKey('accountChangedAt', $diffs);
        $this->assertSame(AuditSecurityProvider::Parents, $diffs['accountChangedVia']['new']);
        $this->assertSame('eltern@example.com', $diffs['accountChangedBy']['new']);
        $this->assertArrayNotHasKey('iban', $diffs);
        $this->assertArrayNotHasKey('encryptedIban', $diffs);
    }

    public function testApiTokenIsNeverRecorded(): void {
        [ $fields, $values ] = $this->readWholeLog();

        $this->assertNotContains('accessTokenHash', $fields);
        $this->assertStringNotContainsString(self::API_TOKEN, implode("\n", $values));
        $this->assertStringNotContainsString(hash('sha256', self::API_TOKEN), implode("\n", $values));
        $this->assertNotEmpty($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM api_access_token_audit'), 'The token itself is recorded.');
    }

    /**
     * The log is written when the transaction of the change is committed, so a change rolled back leaves no entry.
     */
    public function testRolledBackChangeIsNotRecorded(): void {
        $id = $this->createOrder()->getId();
        $connection = $this->em()->getConnection();

        $connection->beginTransaction();
        $this->em()->find(Order::class, $id)->setDepositorFirstname('Erwin');
        $this->em()->flush();
        $connection->rollBack();

        $this->assertCount(0, $this->fetchAuditRows('order_audit', $id, 'update'));
    }

    public function testEntriesAreShown(): void {
        $id = $this->createOrder()->getId();
        $this->submitEditForm($id, [ 'order[depositorPhoneNumber]' => '02405 7654321' ]);

        $this->login('admin@example.com');
        $this->client->request('GET', sprintf('/admin/audit/App-Entity-Order/%d', $id));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '+4924057654321');
        self::assertSelectorTextContains('body', 'Herkunft: Elternseiten');
    }

    /**
     * Known issue of damienharper/auditor 3.4: it keeps a change rolled back and records it with the next change of the
     * same process. This test fails once an update fixes that, so that the expectation can be turned around.
     */
    public function testRolledBackChangeIsRecordedWithNextChange(): void {
        $id = $this->createOrder()->getId();
        $connection = $this->em()->getConnection();

        $connection->beginTransaction();
        $this->em()->find(Order::class, $id)->setDepositorFirstname('Erwin');
        $this->em()->flush();
        $connection->rollBack();
        $this->em()->clear();

        $this->em()->find(Order::class, $id)->setDepositorLastname('Muster');
        $this->em()->flush();

        $recordedFields = [ ];
        foreach($this->fetchAuditRows('order_audit', $id, 'update') as $entry) {
            $recordedFields = [ ...$recordedFields, ...array_keys(json_decode($entry['diffs'], true)) ];
        }
        $this->assertContains('depositorLastname', $recordedFields);
        $this->assertContains('depositorFirstname', $recordedFields, 'The auditor no longer records changes rolled back. Turn this expectation around.');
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

    /**
     * The recorded changes are stored as JSON, so they are decoded to find each field and value as recorded.
     *
     * @return array{0: string[], 1: string[]} names of the recorded fields and all values of the log
     */
    private function readWholeLog(): array {
        $connection = $this->em()->getConnection();
        $fields = [ ];
        $values = [ ];

        foreach($connection->fetchFirstColumn("SHOW TABLES LIKE '%\\_audit'") as $table) {
            foreach($connection->fetchAllAssociative(sprintf('SELECT * FROM `%s`', $table)) as $row) {
                foreach($row as $value) {
                    $decoded = is_string($value) ? json_decode($value, true) : null;

                    if(is_array($decoded)) {
                        $this->collect($decoded, $fields, $values);
                    } elseif($value !== null) {
                        $values[] = (string)$value;
                    }
                }
            }
        }

        return [ array_values(array_unique($fields)), $values ];
    }

    /**
     * @param string[] $fields
     * @param string[] $values
     */
    private function collect(array $data, array &$fields, array &$values): void {
        foreach($data as $key => $value) {
            if(is_string($key)) {
                $fields[] = $key;
            }

            if(is_array($value)) {
                $this->collect($value, $fields, $values);
            } elseif($value !== null) {
                $values[] = (string)$value;
            }
        }
    }
}
