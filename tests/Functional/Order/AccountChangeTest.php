<?php

namespace App\Tests\Functional\Order;

use App\Audit\AuditSecurityProvider;
use App\Tests\Functional\FunctionalTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\Events;
use RuntimeException;
use Symfony\Component\DomCrawler\Form;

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

    public function testChangeOfOtherDataKeepsLastChangeOfAccount(): void {
        $id = $this->createOrderChangedEarlier();

        $this->submitEditForm($id, [ 'order[siblings][0][firstname]' => 'Lena-Marie' ]);

        $row = $this->fetchOrderRow($id);
        $this->assertSame('Lena-Marie', $this->em()->getConnection()->fetchOne('SELECT firstname FROM student_sibling WHERE order_id = ?', [ $id ]));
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

    /**
     * Parents may have the form open while the school changes the order. Saving it must not undo the change.
     */
    public function testOutdatedFormOfParentsIsNotSaved(): void {
        $id = $this->createOrder()->getId();
        $uuid = $this->fetchOrderRow($id)['uuid'];
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $uuid));
        $form = $crawler->filter('form[name="order"]')->form([ 'order[depositorPhoneNumber]' => '02405 7654321' ]);
        $form['order[siblings][0][confirm]']->tick();
        $form['order[confirm]']->tick();

        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_lastname = ? WHERE id = ?', [ 'Neumann', $id ]);
        $this->em()->clear();
        $before = $this->fetchOrderRow($id);

        $this->client->submit($form);
        self::assertResponseRedirects(sprintf('/orders/%s/edit', $uuid));
        $this->assertSame($before, $this->fetchOrderRow($id));

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ihre Eingaben wurden nicht gespeichert.');
        $this->assertSame('Neumann', $crawler->filter('input[name="order[depositorLastname]"]')->attr('value'));
    }

    /**
     * The school cannot change the order between the comparison of the checksum and saving.
     */
    public function testOrderIsLockedWhileParentsSave(): void {
        $id = $this->createOrder()->getId();
        $form = $this->openEditForm($id);
        $listener = new class($this->connectAsSchool(), $id) {

            public bool|null $isLocked = null;

            public function __construct(private readonly Connection $school, private readonly int $id) { }

            public function onFlush(): void {
                try {
                    $this->school->executeStatement('UPDATE `order` SET depositor_lastname = ? WHERE id = ?', [ 'Neumann', $this->id ]);
                    $this->isLocked = false;
                } catch(LockWaitTimeoutException) {
                    $this->isLocked ??= true;
                }
            }
        };
        $this->em()->getEventManager()->addEventListener(Events::onFlush, $listener);

        $this->client->submit($form);

        self::assertResponseRedirects(sprintf('/orders/%s', $this->fetchOrderRow($id)['uuid']));
        $this->assertTrue($listener->isLocked);
        $this->assertSame('+4924057654321', $this->fetchOrderRow($id)['depositor_phone_number']);
    }

    /**
     * Parents may try again if the school saves a change of the order at the same moment.
     */
    public function testParentsLearnThatOrderIsLocked(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);
        $form = $this->openEditForm($id);
        $school = $this->connectAsSchool();
        $school->beginTransaction();
        $school->executeStatement('UPDATE `order` SET depositor_lastname = ? WHERE id = ?', [ 'Neumann', $id ]);
        $this->em()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->client->submit($form);
        $school->rollBack();

        self::assertResponseRedirects(sprintf('/orders/%s/edit', $before['uuid']));
        $this->assertSame($before, $this->fetchOrderRow($id));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Bitte versuchen Sie es gleich noch einmal.');
    }

    /**
     * The database ends one of two changes which block each other, and the parents may try again as well.
     */
    public function testParentsLearnOfDeadlock(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);
        $form = $this->openEditForm($id);
        $this->em()->getEventManager()->addEventListener(Events::preUpdate, $this->createDeadlockListener());

        $this->client->submit($form);

        self::assertResponseRedirects(sprintf('/orders/%s/edit', $before['uuid']));
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    /**
     * Trying again does not help with any other error.
     */
    public function testOtherErrorIsNotTakenForLock(): void {
        $id = $this->createOrder()->getId();
        $before = $this->fetchOrderRow($id);
        $form = $this->openEditForm($id);
        $this->em()->getEventManager()->addEventListener(Events::preUpdate, new class {

            public function preUpdate(): void {
                throw new RuntimeException();
            }
        });

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(500);
        $this->assertSame($before, $this->fetchOrderRow($id));
    }

    private function openEditForm(int $id): Form {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $this->fetchOrderRow($id)['uuid']));
        $form = $crawler->filter('form[name="order"]')->form([ 'order[depositorPhoneNumber]' => '02405 7654321' ]);
        $form['order[siblings][0][confirm]']->tick();
        $form['order[confirm]']->tick();
        $this->em()->clear();
        $this->client->disableReboot(); // keeps the connection and its listeners

        return $form;
    }

    private function connectAsSchool(): Connection {
        $connection = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        return $connection;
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
