<?php

namespace App\Tests\Functional\Admin;

use App\Entity\ApiAccessToken;
use App\Entity\Order;
use App\Entity\User;
use App\Import\Cities\OpenPlzApiClient;
use App\Order\Continuation\ContinueOrderMessage;
use App\Settings\AppSettings;
use App\Settings\ExportSettings;
use App\Settings\ImportSettings;
use App\Settings\OrderSettings;
use App\Settings\ProfileSettings;
use App\Tests\Functional\FunctionalTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\MessageBusInterface;

class AdminPagesTest extends FunctionalTestCase {

    protected function setUp(): void {
        parent::setUp();
        $this->login('admin@example.com');
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function pages(): iterable {
        $pages = [ '/admin' ];

        foreach([ 'city', 'street', 'country', 'ticket', 'fare-level', 'payment-interval', 'stop', 'school', 'student', 'order', 'api-access-token' ] as $entity) {
            $pages[] = sprintf('/admin/%s', $entity);
        }

        foreach([ 'country', 'ticket', 'fare-level', 'payment-interval', 'api-access-token' ] as $entity) {
            $pages[] = sprintf('/admin/%s/new', $entity);
        }

        array_push($pages, '/admin/order/create', '/admin/order/export', '/admin/order/export/siblings', '/admin/order/export/bezreg', '/admin/order/continue', '/admin/order/differences');
        array_push($pages, '/admin/student/import', '/admin/student/import/buscompany', '/admin/student/import/studentdata');
        array_push($pages, '/admin/settings/app', '/admin/settings/orders', '/admin/settings/profile', '/admin/settings/export');
        array_push($pages, '/admin/logs', '/admin/messenger', '/admin/messenger/history', '/admin/audit');

        foreach($pages as $page) {
            yield $page => [ $page ];
        }
    }

    #[DataProvider('pages')]
    public function testPageIsShown(string $page): void {
        $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
    }

    public function testStudentIsShownOnMap(): void {
        $this->client->request('GET', sprintf('/admin/student/%d/maps', $this->findStudent('90001')->getId()));

        self::assertResponseRedirects();
        $this->assertStringContainsString('origin=Lindenweg 4, 52146 Würselen', $this->client->getResponse()->headers->get('Location'));
    }

    public function testParentsHaveNoAccess(): void {
        $this->login('eltern@example.com');
        $this->client->request('GET', '/admin/order');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function pagesForRoles(): iterable {
        $adminPages = [ 'settings/app', 'settings/orders', 'settings/profile', 'settings/import', 'settings/export', 'city', 'street', 'country', 'ticket', 'fare-level', 'payment-interval', 'api-access-token', 'api-access-token/new', 'audit' ];

        foreach($adminPages as $page) {
            foreach([ 'ROLE_STUDENT_ADMIN', 'ROLE_ORDER_ADMIN' ] as $role) {
                yield sprintf('%s %s', $page, $role) => [ $page, $role, 403 ];
            }
        }

        yield 'student ROLE_STUDENT_ADMIN' => [ 'student', 'ROLE_STUDENT_ADMIN', 200 ];
        yield 'order ROLE_ORDER_ADMIN' => [ 'order', 'ROLE_ORDER_ADMIN', 200 ];
        yield 'order/create ROLE_ORDER_ADMIN' => [ 'order/create', 'ROLE_ORDER_ADMIN', 200 ];
    }

    /**
     * Settings, catalogs, API tokens and the audit log are reserved for ROLE_ADMIN, as the menu shows.
     */
    #[DataProvider('pagesForRoles')]
    public function testPagesDependOnRole(string $page, string $role, int $expectedStatusCode): void {
        $user = $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]);
        $user->setRoles([ 'ROLE_USER', $role ]);
        $this->em()->flush();

        $this->login('api@example.com');
        $this->client->request('GET', sprintf('/admin/%s', $page));
        self::assertResponseStatusCodeSame($expectedStatusCode);
    }

    public function testOrderList(): void {
        $this->createOrder();

        $this->client->request('GET', '/admin/order');
        self::assertSelectorTextContains('table.datagrid tbody', 'Mustermann');

        $this->client->request('GET', '/admin/order?filters%5BisIncorrect%5D=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('table.datagrid tbody', 'Mustermann');
    }

    public function testOrderDetails(): void {
        $id = $this->createOrder()->getId();

        $this->client->request('GET', sprintf('/admin/order/%d', $id));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', self::IBAN_PREVIEW);
        self::assertSelectorTextContains('body', 'Lena');
    }

    public function testShowingOrderDoesNotChangeIt(): void {
        $this->setCheckWindow('-2 years');
        $id = $this->createOrder(createdAt: '-1 year')->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        foreach([ '/admin/order/%d', '/admin/order/%d/edit' ] as $page) {
            $this->client->request('GET', sprintf($page, $id));
            self::assertResponseIsSuccessful();
        }

        $this->assertOnlyCheckResultChanged($row, $id);
    }

    public function testEditOrder(): void {
        $id = $this->createOrder()->getId();
        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="Order"]')->form([
            'Order[depositorFirstname]' => 'Erwin',
            'Order[busCompanyCustomerId]' => 'K-4711',
            'Order[siblings][0][firstname]' => 'Lena Marie'
        ]));
        self::assertResponseRedirects();

        $order = $this->em()->find(Order::class, $id);
        $this->assertSame('Erwin', $order->getDepositorFirstname());
        $this->assertSame('K-4711', $order->getBusCompanyCustomerId());
        $this->assertSame('Lena Marie', $order->getSiblings()->first()->getFirstname());
        $this->assertSame($encryptedIban, $order->getEncryptedIban());
        $this->assertSame('admin@example.com', $order->getUpdatedBy());
    }

    /**
     * The import stores a missing house number as empty, which must not keep the school from saving the order.
     */
    public function testOrderWithoutHouseNumberCanBeSaved(): void {
        $id = $this->createOrder()->setHouseNumber('')->getId();
        $this->em()->flush();

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->assertNull($crawler->filter('input[name="Order[houseNumber]"]')->attr('required'), 'The browser must not insist on a house number.');
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[busCompanyCustomerId]' => 'K-4711' ]));

        self::assertResponseRedirects();
        $row = $this->fetchOrderRow($id);
        $this->assertSame([ '', 'K-4711' ], [ $row['house_number'], $row['bus_company_customer_id'] ]);
    }

    /**
     * An order keeps the data it was placed with, so the school changes the route of a running order in the order itself.
     */
    public function testEditRouteOfOrder(): void {
        $id = $this->createOrder()->getId();
        $school = $this->assignPrimarySchoolAsPublicSchool('90002');

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $form = $crawler->filter('form[name="Order"]')->form();
        $form->disableValidation();
        $form['Order[publicSchool][autocomplete]'] = (string)$school->getId();
        $form['Order[confirmedDistanceToSchool]'] = '7,25';
        $form['Order[confirmedDistanceToPublicSchool]'] = '1,5';
        $this->client->submit($form);
        self::assertResponseRedirects();

        $row = $this->fetchOrderRow($id);
        $this->assertSame([ $school->getId(), 7.3, 1.5 ], [ $row['public_school_id'], $row['confirmed_distance_to_school'], $row['confirmed_distance_to_public_school'] ]);
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function invalidIbans(): iterable {
        yield 'wrong check digits' => [ 'DE00370400440532013000' ];
        yield 'preview' => [ '******************1234' ];
        yield 'empty' => [ '' ];
    }

    /**
     * A preview or an invalid IBAN would replace the encrypted IBAN, which then cannot be restored.
     */
    #[DataProvider('invalidIbans')]
    public function testInvalidIbanIsRejected(string $iban): void {
        $id = $this->createOrder()->getId();
        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[iban]' => $iban ]));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame($encryptedIban, $this->fetchOrderRow($id)['encrypted_iban']);
    }

    /**
     * The IBAN is stored as the parents enter it, without spaces of any kind and in capitals.
     */
    public function testIbanIsStoredWithoutSpaces(): void {
        $id = $this->createOrder()->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[iban]' => "de02 1203\u{00A0}0000\u{202F}0000 2020 51" ]));

        self::assertResponseRedirects();
        $row = $this->fetchOrderRow($id);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($row['encrypted_iban']));
        $this->assertSame(self::OTHER_IBAN_PREVIEW, $row['iban']);
    }

    public function testAccountHolderBornAfterEffectiveDateIsRejected(): void {
        $id = $this->createOrder()->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form([ 'Order[depositorBirthday]' => '2090-01-01' ]));

        self::assertResponseStatusCodeSame(422);
        $this->assertSame('1980-01-01', $this->fetchOrderRow($id)['depositor_birthday']);
    }

    public function testCreateOrder(): void {
        $crawler = $this->client->request('GET', '/admin/order/create');
        $this->client->submit($crawler->filter('form[name="choose_student_for_order"]')->form([
            'choose_student_for_order[student]' => (string)$this->findStudent('90002')->getId()
        ]));
        self::assertResponseRedirects();

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="Order"]')->form([
            'Order[depositorFirstname]' => 'Erika',
            'Order[depositorLastname]' => 'Mustermann',
            'Order[depositorBirthday]' => '1980-01-01',
            'Order[depositorStreet]' => 'Lindenweg',
            'Order[depositorHouseNumber]' => '4',
            'Order[depositorPlz]' => '52146',
            'Order[depositorCity]' => 'Würselen',
            'Order[depositorPhoneNumber]' => '+4924051234567',
            'Order[depositorEmail]' => 'erika@example.com',
            'Order[iban]' => self::IBAN
        ]);
        $this->assertSame('Lena', $form['Order[firstname]']->getValue());
        $this->client->submit($form);
        self::assertResponseRedirects();

        $order = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Lena' ]);
        $this->assertSame('90002', $order->getStudent()->getExternalId());
        $this->assertSame(self::IBAN, $this->decrypt($order->getEncryptedIban()));
    }

    /**
     * The school office enters an order later than the parents, whose order lists the child already.
     */
    public function testMissingSiblingIsShownAfterCreatingOrder(): void {
        $this->createOrder('90001', '90002');
        $this->testCreateOrder();

        $this->client->followRedirect();
        self::assertAnySelectorTextContains('#flash-messages', 'In der Bestellung von Lena Mustermann fehlt Erik Mustermann als Geschwisterkind.');
    }

    public function testStudentDetails(): void {
        $this->client->request('GET', sprintf('/admin/student/%d', $this->findStudent('90001')->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Würselen Markt');
    }

    public function testOtherSchoolThanPublicGymnasiumIsShownAsWarning(): void {
        $this->assignPrimarySchoolAsPublicSchool('90001');

        foreach([ '/admin/student/%d', '/admin/student/%d/edit' ] as $page) {
            $this->client->request('GET', sprintf($page, $this->findStudent('90001')->getId()));
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.alert-warning', 'kein öffentliches Gymnasium');
        }
    }

    public function testEditStudent(): void {
        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="Student"]')->form([
            'Student[busCompanyCustomerId]' => 'K-4711',
            'Student[distanceToSchool]' => '3,4',
            'Student[confirmedDistanceToPublicSchool]' => '7,25'
        ]));
        self::assertResponseRedirects();

        $student = $this->findStudent('90001');
        $this->assertSame('K-4711', $student->getBusCompanyCustomerId());
        $this->assertSame(3.4, $student->getDistanceToSchool());
        $this->assertSame(5.1, $student->getConfirmedDistanceToSchool());
        $this->assertSame(7.3, $student->getConfirmedDistanceToPublicSchool());
    }

    /**
     * The school withdraws a confirmation by clearing the distance.
     */
    public function testEmptyDistanceIsNotConfirmed(): void {
        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));

        $this->client->submit($crawler->filter('form[name="Student"]')->form([
            'Student[distanceToSchool]' => '',
            'Student[confirmedDistanceToSchool]' => '',
            'Student[distanceToPublicSchool]' => '',
            'Student[confirmedDistanceToPublicSchool]' => ''
        ]));

        self::assertResponseRedirects();
        $student = $this->findStudent('90001');
        $this->assertSame(
            [ 0.0, 0.0, 0.0, 0.0 ],
            [ $student->getDistanceToSchool(), $student->getConfirmedDistanceToSchool(), $student->getDistanceToPublicSchool(), $student->getConfirmedDistanceToPublicSchool() ]
        );
    }

    /**
     * Only distances changed by parents need a new confirmation.
     */
    public function testStudentAdminKeepsConfirmedDistance(): void {
        $user = $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]);
        $user->setRoles([ 'ROLE_USER', 'ROLE_STUDENT_ADMIN' ]);
        $this->em()->flush();

        $this->login('api@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));
        $this->client->submit($crawler->filter('form[name="Student"]')->form([
            'Student[distanceToSchool]' => '3,4',
            'Student[confirmedDistanceToSchool]' => '3,4'
        ]));
        self::assertResponseRedirects();

        $student = $this->findStudent('90001');
        $this->assertSame(3.4, $student->getDistanceToSchool());
        $this->assertSame(3.4, $student->getConfirmedDistanceToSchool());
    }

    public function testSchoolAutocompletion(): void {
        $crawler = $this->client->request('GET', sprintf('/admin/student/%d/edit', $this->findStudent('90001')->getId()));

        $this->client->request('GET', $crawler->filter('select[name="Student[publicSchool][autocomplete]"]')->attr('data-ea-autocomplete-endpoint-url') . '&query=Alsdorf');
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('990002', $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('990001', $this->client->getResponse()->getContent());
    }

    /**
     * Who may edit orders can also search for the students and schools of siblings, but not see their lists.
     */
    public function testAutocompletionOfOrderForm(): void {
        $id = $this->createOrder()->getId();
        $user = $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]);
        $user->setRoles([ 'ROLE_USER', 'ROLE_ORDER_ADMIN' ]);
        $this->em()->flush();

        $this->login('api@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $urls = $crawler->filter('select[data-ea-autocomplete-endpoint-url]')->each(fn($select) => $select->attr('data-ea-autocomplete-endpoint-url'));

        $results = '';
        foreach($urls as $url) {
            $this->client->request('GET', $url . '&query=');
            self::assertResponseIsSuccessful();
            $results .= $this->client->getResponse()->getContent();
        }

        $this->assertStringContainsString('Mustermann', $results);
        $this->assertStringContainsString('990002', $results);

        foreach([ '/admin/student', '/admin/school' ] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testCreateApiAccessToken(): void {
        $user = $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'api@example.com' ]);

        $crawler = $this->client->request('GET', '/admin/api-access-token/new');
        $this->client->submit($crawler->filter('form[name="ApiAccessToken"]')->form([
            'ApiAccessToken[user]' => (string)$user->getId(),
            'ApiAccessToken[description]' => 'Neues Token'
        ]));
        self::assertResponseRedirects();

        $this->client->followRedirect();
        $this->assertSame(1, preg_match('/Neues Token: ([0-9a-f]{64})/', $this->client->getResponse()->getContent(), $match));
        $token = $match[1];

        $this->assertSame(0, (int)$this->em()->getConnection()->fetchOne('SELECT can_write FROM api_access_token WHERE description = ?', [ 'Neues Token' ]));

        $this->client->request('GET', '/api/students', server: [ 'HTTP_AUTHORIZATION' => sprintf('Bearer %s', $token) ]);
        self::assertResponseIsSuccessful();
    }

    /**
     * The portal stores only the hash of a token and never shows the token again, so neither a copy of the database nor
     * the admin area grants access to the API.
     */
    public function testApiAccessTokenIsStoredAsHashOnly(): void {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM api_access_token WHERE description = ?', [ 'Token für Tests' ]);
        $this->assertSame(hash('sha256', self::API_TOKEN), $row['access_token_hash']);
        $this->assertNotContains(self::API_TOKEN, $row);

        $this->client->request('GET', sprintf('/admin/api-access-token/%d', $row['id']));
        self::assertResponseIsSuccessful();
        $this->assertStringNotContainsString(self::API_TOKEN, $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString($row['access_token_hash'], $this->client->getResponse()->getContent());
    }

    public function testApiAccessTokenCanBeAllowedToWrite(): void {
        $id = $this->em()->getRepository(ApiAccessToken::class)->findOneBy([ 'accessTokenHash' => ApiAccessToken::hash(self::API_TOKEN) ])->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/api-access-token/%d/edit', $id));
        $form = $crawler->filter('form[name="ApiAccessToken"]')->form();
        $form['ApiAccessToken[canWrite]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        $this->assertTrue($this->em()->find(ApiAccessToken::class, $id)->canWrite());
        $this->assertFalse($this->em()->find(ApiAccessToken::class, $id)->canCreateAndDelete());
    }

    public function testApiAccessTokenCanGetFurtherRights(): void {
        $id = $this->em()->getRepository(ApiAccessToken::class)->findOneBy([ 'accessTokenHash' => ApiAccessToken::hash(self::API_TOKEN) ])->getId();

        $crawler = $this->client->request('GET', sprintf('/admin/api-access-token/%d/edit', $id));
        $form = $crawler->filter('form[name="ApiAccessToken"]')->form();
        $form['ApiAccessToken[canCreateAndDelete]']->tick();
        $form['ApiAccessToken[canChangeSettings]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        $this->assertTrue($this->em()->find(ApiAccessToken::class, $id)->canCreateAndDelete());
        $this->assertTrue($this->em()->find(ApiAccessToken::class, $id)->canChangeSettings());
    }

    public function testSaveAppSettings(): void {
        $this->submitSettings('app', [ 'form[schoolName]' => 'Testgymnasium', 'form[toSchoolName]' => 'zum Testgymnasium' ]);

        $settings = $this->getSettings(AppSettings::class);
        $this->assertSame('Testgymnasium', $settings->schoolName);
        $this->assertSame('zum Testgymnasium', $settings->toSchoolName);
    }

    public function testSaveOrderSettings(): void {
        $this->submitSettings('orders', [
            'form[schoolYear]' => '2027',
            'form[windowStart]' => '2026-05-01',
            'form[windowEnd]' => '2026-06-30',
            'form[minimumDistanceSekI]' => '3,46',
            'form[minimumDistanceSekII]' => ''
        ]);

        $settings = $this->getSettings(OrderSettings::class);
        $this->assertSame(2027, $settings->schoolYear);
        $this->assertSame('2026-05-01', $settings->windowStart->format('Y-m-d'));
        $this->assertSame('2026-06-30', $settings->windowEnd->format('Y-m-d'));
        $this->assertSame([ 3.5, null ], [ $settings->minimumDistanceSekI, $settings->minimumDistanceSekII ]);
        $this->assertSame([ '2' ], $settings->requiredStatusForOrder);
        $this->assertSame([ 'Die Angaben sind **richtig**.' ], $settings->confirmations);
        $this->assertSame(990001, $settings->school->getSchoolNumber());
    }

    /**
     * All orders of one run must be continued with the same rules.
     *
     * @param array<string, mixed> $collections
     */
    #[TestWith([ [ 'form[minimumDistanceSekI]' => '9' ] ])]
    #[TestWith([ [ 'form[schoolYear]' => '2027' ] ])]
    #[TestWith([ [ ], [ 'requiredStatusForOrder' => [ 1 => 'Aktive' ] ] ])]
    public function testRulesStayWhileContinuationRuns(array $values, array $collections = [ ]): void {
        $before = $this->fetchOrderSettings();
        $this->startContinuation();

        $this->postSettings('orders', $values, $collections);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'Fortschreibung läuft noch');
        $this->assertSame($before, $this->fetchOrderSettings());
    }

    public function testOtherSettingsAreSavedWhileContinuationRuns(): void {
        $this->startContinuation();

        $this->submitSettings('orders', [ 'form[checkWindowStart]' => '2026-04-01', 'form[checkWindowEnd]' => '2026-07-31', 'form[legalAge]' => '19' ]);

        $settings = $this->getSettings(OrderSettings::class);
        $this->assertSame('2026-04-01', $settings->checkWindowStart->format('Y-m-d'));
        $this->assertSame(19, $settings->legalAge);
    }

    public function testSaveProfileSettings(): void {
        $this->submitSettings('profile', [ 'form[lockStopIfDistanceIsConfirmed]' => true ]);

        $settings = $this->getSettings(ProfileSettings::class);
        $this->assertTrue($settings->lockStopIfDistanceIsConfirmed);
        $this->assertFalse($settings->lockDistanceToSchoolIfConfirmed);
    }

    /**
     * A page saves only its own settings. Incomplete settings of other pages, as after a new installation, must not
     * prevent this.
     */
    public function testSettingsAreSavedWhileOtherSettingsAreIncomplete(): void {
        $this->em()->getConnection()->executeStatement('DELETE FROM setting WHERE `key` = ?', [ 'app' ]);

        $this->submitSettings('profile', [ 'form[lockStopIfDistanceIsConfirmed]' => true ]);

        $this->assertTrue($this->getSettings(ProfileSettings::class)->lockStopIfDistanceIsConfirmed);
    }

    public function testSaveExportSettings(): void {
        $this->submitSettings('export', [ 'form[studentIdPrefix]' => 'WUE-' ], [
            'additionalColumns' => [ [ 'key' => 'Mandant', 'value' => '12', 'type' => 'integer' ] ]
        ]);

        $settings = $this->getSettings(ExportSettings::class);
        $this->assertSame('WUE-', $settings->studentIdPrefix);
        $this->assertSame([ 'Mandant: 12 (integer)' ], array_map(strval(...), $settings->additionalColumns));
    }

    /**
     * The choices of this form are requested from an external service, which must not be necessary to run the tests.
     */
    public function testSaveImportSettings(): void {
        $federalStates = '[{"key":"05","name":"Nordrhein-Westfalen"}]';
        $responses = new MockHandler(array_fill(0, 4, new Response(200, [ 'Content-Type' => 'application/json' ], $federalStates)));
        $this->client->disableReboot();
        self::getContainer()->set(OpenPlzApiClient::class, new OpenPlzApiClient(client: new Client([ 'handler' => HandlerStack::create($responses) ])));

        $this->submitSettings('import', [ 'form[importPlzStart]' => '52000', 'form[federalState]' => '05' ], [
            'replacements' => [ [ 'key' => 'Str.', 'value' => 'Straße' ] ]
        ]);

        $settings = $this->getSettings(ImportSettings::class);
        $this->assertSame(52000, $settings->importPlzStart);
        $this->assertSame('05', $settings->federalState);
        $this->assertSame([ 'Str.: Straße (string)' ], array_map(strval(...), $settings->replacements));
    }

    /**
     * The order of a sibling may belong to the parents, so it is not changed for them. The school office learns which
     * order lacks a sibling, in whichever of both it is missing, and gets a link to it.
     */
    public function testMissingSiblingIsShownAfterSaving(): void {
        $this->findStudent('90001')->setLastname('Muster<b>mann');
        $this->findStudent('90002')->setLastname('Muster<i>frau');
        $this->em()->flush();
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', null)->getId();

        foreach([ $erik, $lena ] as $id) {
            $this->saveOrder($id);
            self::assertAnySelectorTextContains('#flash-messages', 'In der Bestellung von Lena Muster<i>frau fehlt Erik Muster<b>mann als Geschwisterkind.');
            self::assertSelectorCount(1, sprintf('#flash-messages a[href$="/admin/order/%d/edit"]', $lena));
        }

        $this->em()->clear();
        $this->assertCount(0, $this->em()->find(Order::class, $lena)->getSiblings());
    }

    /**
     * Parents may have ordered while the sibling still was at another school, so their order names that school.
     */
    public function testMissingSiblingFromFormerSchoolIsShown(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $this->addAsSiblingAtOtherSchool($erik, '90002');
        $lena = $this->createOrder('90002', null)->getId();

        foreach([ $erik, $lena ] as $id) {
            $this->saveOrder($id);
            self::assertAnySelectorTextContains('#flash-messages', 'In der Bestellung von Lena Mustermann fehlt Erik Mustermann als Geschwisterkind.');
        }
    }

    /**
     * Orders which list each other are complete.
     */
    public function testNoMissingSiblingIsShownForCompleteOrders(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $this->addAsSiblingAtOtherSchool($erik, '90002');
        $this->saveOrder($erik);
        self::assertSelectorNotExists('#flash-messages');

        $this->createOrder('90002', '90001');
        $this->saveOrder($erik);
        self::assertSelectorNotExists('#flash-messages');
    }

    /**
     * Another student with the same birthday is no sibling, and neither does an order of another school year count for a
     * child listed with the former school.
     */
    #[TestWith([ 'Mia', 2026 ])]
    #[TestWith([ 'Lena', 2025 ])]
    public function testNoMissingSiblingIsShownForOtherChildOrYear(string $firstname, int $schoolYear): void {
        $erik = $this->createOrder('90001', null)->getId();
        $this->addAsSiblingAtOtherSchool($erik, '90002');
        $lena = $this->createOrder('90002', null, schoolYear: $schoolYear)->getId();
        $this->findStudent('90002')->setFirstname($firstname);
        $this->em()->flush();

        foreach([ $erik, $lena ] as $id) {
            $this->saveOrder($id);
            self::assertSelectorNotExists('#flash-messages');
        }
    }

    /**
     * Orders of another school year may list other siblings.
     */
    public function testNoMissingSiblingIsShownForOtherSchoolYear(): void {
        $this->createOrder('90001', '90002', '-1 year', 2025);
        $this->createOrder('90002', null, '-2 years', 2024);
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', null, '+0 days', 2027)->getId();

        foreach([ $erik, $lena ] as $id) {
            $this->saveOrder($id);
            self::assertSelectorNotExists('#flash-messages');
        }
    }

    private function saveOrder(int $id): void {
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $this->client->submit($crawler->filter('form[name="Order"]')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    /**
     * The school office deletes an order for the parents, so the order of a sibling no longer lists the child and its
     * ticket no longer counts it.
     */
    public function testDeletedOrderIsRemovedFromOrdersOfSiblings(): void {
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001')->getId();
        $this->assertSame('2. Kind', $this->em()->find(Order::class, $lena)->getTicket()->getName());

        $crawler = $this->client->request('GET', '/admin/order');
        $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
        $this->client->request('POST', sprintf('/admin/order/%d/delete', $erik), [ 'token' => $token ]);
        self::assertResponseRedirects();

        $this->em()->clear();
        $this->assertNull($this->em()->find(Order::class, $erik));
        $order = $this->em()->find(Order::class, $lena);
        $this->assertCount(0, $order->getSiblings());
        $this->assertSame('1. Kind', $order->getTicket()->getName());
    }

    /**
     * The school chooses ticket and fare level of other school years, so their orders keep the siblings as they are.
     */
    public function testDeletedOrderOfOtherSchoolYearKeepsOrdersOfSiblings(): void {
        $erik = $this->createOrder('90001', '90002', '-1 year', 2025)->getId();
        $lena = $this->createOrder('90002', '90001', '-1 year', 2025)->getId();

        $crawler = $this->client->request('GET', '/admin/order');
        $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
        $this->client->request('POST', sprintf('/admin/order/%d/delete', $erik), [ 'token' => $token ]);
        self::assertResponseRedirects();

        $this->em()->clear();
        $this->assertNull($this->em()->find(Order::class, $erik));
        $this->assertCount(1, $this->em()->find(Order::class, $lena)->getSiblings());
    }

    private function submitSettings(string $page, array $values, array $collections = [ ]): void {
        $this->postSettings($page, $values, $collections);
        self::assertResponseRedirects();
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $collections Values of collections, the fields of which are added by JavaScript
     */
    private function postSettings(string $page, array $values, array $collections): void {
        $crawler = $this->client->request('GET', sprintf('/admin/settings/%s', $page));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="form"]')->form($values);
        $this->client->request('POST', $form->getUri(), array_merge_recursive($form->getPhpValues(), [ 'form' => $collections ]));
    }

    private function startContinuation(): void {
        $id = $this->createOrder('90001', null, schoolYear: 2025)->getId();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ContinueOrderMessage($id, [ ], 2026));
        self::$kernel->reboot(null); // the settings in use belong to entities which are no longer managed
    }

    private function fetchOrderSettings(): array {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM setting ORDER BY id');
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function getSettings(string $class): object {
        self::ensureKernelShutdown();
        self::bootKernel();
        return self::getContainer()->get(SettingsManagerInterface::class)->get($class);
    }
}
