<?php

namespace App\Tests\Functional\Order;

use App\Entity\Country;
use App\Entity\Order;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\StudentSibling;
use App\Entity\User;
use App\Settings\OrderSettings;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class OrderPagesTest extends FunctionalTestCase {

    public function testList(): void {
        $this->createOrder();

        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mustermann');
        self::assertSelectorTextContains('body', '1. Kind');
    }

    /**
     * Tickets are ordered for the next school year, so the last grade gets none. Classes without a known following
     * grade can order.
     */
    public function testOrderingDependsOnFollowupGrade(): void {
        $this->findStudent('90001')->setGrade('Q2');
        $this->findStudent('90002')->setGrade('IVK');
        $this->em()->flush();

        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.bs-callout-warning');
        self::assertSelectorTextContains('.bs-callout-warning', 'da Q2 die letzte Jahrgangsstufe ist');

        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseRedirects('http://localhost/orders');

        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90002')->getUuid()));
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string[], bool}>
     */
    public static function requiredStatus(): iterable {
        yield 'status of the student' => [ [ 'Neuaufnahme', '2' ], true ];
        yield 'other status' => [ [ 'Aktive' ], false ];
        yield 'no status' => [ [ ], true ];
    }

    /**
     * @param string[] $requiredStatus
     */
    #[DataProvider('requiredStatus')]
    public function testOrderingDependsOnStatus(array $requiredStatus, bool $canOrder): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->requiredStatusForOrder = $requiredStatus;
        $settingsManager->save();

        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');
        self::assertSelectorCount($canOrder ? 0 : 2, '.bs-callout-warning');

        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        $canOrder ? self::assertResponseIsSuccessful() : self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * Showing orders checks them, but must not change them.
     */
    public function testListDoesNotChangeOrders(): void {
        $this->setCheckWindow('-2 years');
        $id = $this->createOrder(createdAt: '-1 year')->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        $this->login('eltern@example.com');
        $this->client->request('GET', '/orders');
        self::assertResponseIsSuccessful();

        $this->assertOnlyCheckResultChanged($row, $id);
    }

    public function testPlaceOrder(): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form();
        $this->assertSame('Lena', $form['order[siblings][0][firstname]']->getValue());

        $form['order[depositorFirstname]'] = 'Erika';
        $form['order[depositorLastname]'] = 'Mustermann';
        $form['order[depositorBirthday]'] = '1980-01-01';
        $form['order[depositorStreet]'] = 'Lindenweg';
        $form['order[depositorHouseNumber]'] = '4';
        $form['order[depositorPlz]'] = '52146';
        $form['order[depositorCity]'] = 'Wuerselen';
        $form['order[depositorCountry]'] = (string)$this->em()->getRepository(Country::class)->findOneBy([ 'isoCode' => 'DE' ])->getId();
        $form['order[depositorPhoneNumber]'] = '02405 1234567';
        $form['order[depositorEmail]'] = 'erika@example.com';
        $form['order[iban]'] = 'de89 3704 0044 0532 0130 00';
        $form['order[siblings][0][confirm]']->tick();
        $form['order[confirm]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/orders');

        $order = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Erik' ]);
        $this->assertSame('+4924051234567', $order->getDepositorPhoneNumber());
        $this->assertSame('Würselen', $order->getDepositorCity());
        $this->assertSame(self::IBAN_PREVIEW, $order->getIban());
        $this->assertSame(self::IBAN, $this->decrypt($order->getEncryptedIban()));
        $this->assertSame('1. Kind', $order->getTicket()->getName());
        $this->assertSame('Preisstufe 1', $order->getFareLevel()->getName());
        $this->assertSame('90002', $order->getSiblings()->first()->getStudentAtSchool()->getExternalId());
        $this->assertSame([ 'Die Angaben sind **richtig**.' ], $order->getConfirmations());
        $this->assertSame('eltern@example.com', $order->getCreatedBy());
    }

    /**
     * Siblings at the school are added from the assigned students and from the previous order. Each of them must be
     * listed once, as the ticket depends on the number of siblings.
     */
    public function testSiblingsOfPreviousOrderAreAddedOnce(): void {
        $this->createOrder(createdAt: '-1 year', schoolYear: 2025);

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $siblings = $crawler->filter('input[name^="order[siblings]"][name$="[firstname]"]')->each(fn($input) => $input->attr('value'));
        $this->assertSame([ 'Lena' ], $siblings);
    }

    public function testSchoolOfSiblingAtOtherSchoolIsTakenOver(): void {
        $id = $this->createOrder(createdAt: '-1 year', schoolYear: 2025)->getId();
        $school = $this->em()->getRepository(School::class)->findOneBy([ 'schoolNumber' => 990002 ]);
        $this->em()->find(Order::class, $id)->addSibling(
            new StudentSibling()
                ->setFirstname('Paul')
                ->setLastname('Mustermann')
                ->setBirthday(new DateTime('2010-05-06'))
                ->setSchool($school)
        );
        $this->em()->flush();

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $paul = $crawler->filter('input[name^="order[siblings]"][name$="[firstname]"][value="Paul"]')->attr('name');
        $schoolField = str_replace('[firstname]', '[school]', $paul);
        $selected = $crawler->filter(sprintf('select[name="%s"] option[selected]', $schoolField))->each(fn($option) => $option->attr('value'));
        $this->assertSame([ (string)$school->getId() ], $selected);
    }

    /**
     * A student listed in an order of a sibling from their former school is not their own sibling.
     */
    public function testFormerSiblingAtOtherSchoolIsNotListedAsOwnSibling(): void {
        $id = $this->createOrder('90001', null)->getId();
        $this->addAsSiblingAtOtherSchool($id, '90002');

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90002')->getUuid()));
        self::assertResponseIsSuccessful();

        $siblings = $crawler->filter('input[name^="order[siblings]"][name$="[firstname]"]')->each(fn($input) => $input->attr('value'));
        $this->assertSame([ 'Erik' ], $siblings);
    }

    /**
     * A sibling who moved from another school to this one is listed once, as the ticket depends on the number of
     * siblings.
     */
    public function testFormerSiblingAtOtherSchoolIsListedOnce(): void {
        $id = $this->createOrder('90001', null, '-1 year', 2025)->getId();
        $this->addAsSiblingAtOtherSchool($id, '90002');

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $siblings = $crawler->filter('input[name^="order[siblings]"][name$="[firstname]"]')->each(fn($input) => $input->attr('value'));
        $this->assertSame([ 'Lena' ], $siblings);
    }

    public function testStudentIsNotOfferedAsOwnSiblingWhenEditing(): void {
        $lena = $this->createOrder('90002', '90001');

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $lena->getUuid()));
        self::assertResponseIsSuccessful();

        $offered = $crawler->filter('select[name="order[siblings][0][studentAtSchool]"] option')->each(fn($option) => $option->attr('value'));
        $this->assertContains((string)$this->findStudent('90001')->getId(), $offered);
        $this->assertNotContains((string)$this->findStudent('90002')->getId(), $offered);
    }

    /**
     * The school may list a sibling who is assigned to other parents only. Parents must be able to save such an order.
     */
    public function testSiblingAssignedToOtherParentsIsKeptWhenEditing(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'eltern@example.com' ])->removeAssociatedBorrower($this->findStudent('90002'));
        $this->em()->flush();

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);

        self::assertResponseRedirects();
        $this->em()->clear();
        $this->assertSame('90002', $this->em()->find(Order::class, $id)->getSiblings()->first()->getStudentAtSchool()?->getExternalId());
    }

    /**
     * Parents confirm the siblings of an order, so the order of a younger sibling lists the student, too.
     */
    public function testStudentIsAddedToOrderOfListedSibling(): void {
        $erik = $this->createOrder('90001', null)->getId();

        $this->submitPlaceForm('90002');

        $this->assertSame([ '90002' ], $this->siblingsAtSchool($erik));
        $this->assertSame('1. Kind', $this->em()->find(Order::class, $erik)->getTicket()->getName());
    }

    /**
     * The ticket of an older sibling is assigned again, as it depends on the siblings listed.
     */
    public function testTicketOfListedSiblingIsAssignedAgain(): void {
        $lena = $this->createOrder('90002', null)->getId();
        $this->assertSame('1. Kind', $this->em()->find(Order::class, $lena)->getTicket()->getName());

        $this->submitPlaceForm('90001');

        $this->assertSame([ '90001' ], $this->siblingsAtSchool($lena));
        $this->assertSame('2. Kind', $this->em()->find(Order::class, $lena)->getTicket()->getName());
    }

    /**
     * A sibling listed from their former school is replaced, so that they count once.
     */
    public function testFormerSiblingAtOtherSchoolIsReplacedInOrderOfListedSibling(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $this->addAsSiblingAtOtherSchool($erik, '90002');

        $this->submitPlaceForm('90002');

        $this->assertSame([ '90002' ], $this->siblingsAtSchool($erik));
        $this->assertCount(1, $this->em()->find(Order::class, $erik)->getSiblings());
    }

    /**
     * Children at the same address need not be siblings, so only siblings listed in the order count.
     */
    public function testOrderOfSiblingNotListedIsNotChanged(): void {
        $erik = $this->createOrder('90001', null)->getId();

        $this->submitPlaceForm('90002', removeSiblings: true);

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    public function testOrderOfSiblingPlacedByOtherAccountIsNotChanged(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ? WHERE id = ?', [ 'admin@example.com', $erik ]);

        $this->submitPlaceForm('90002');

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    public function testStudentIsAddedToOrderOfListedSiblingWhenEditing(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $lena = $this->createOrder('90002', null)->getId();

        $this->submitEditFormWithSibling($lena, '90001');

        self::assertResponseRedirects();
        $this->assertSame([ '90001' ], $this->siblingsAtSchool($lena));
        $this->assertSame([ '90002' ], $this->siblingsAtSchool($erik));
    }

    /**
     * The account which placed the orders counts, even if the other parent changes one of them.
     */
    public function testStudentIsAddedToOrderOfListedSiblingWhenOtherParentEdits(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $lena = $this->createOrder('90002', null)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?', [ 'api@example.com' ]);

        $this->submitEditFormWithSibling($lena, '90001');

        self::assertResponseRedirects();
        $this->assertSame([ '90002' ], $this->siblingsAtSchool($erik));
    }

    /**
     * The school may remove a student from the order of a sibling. That must last if parents change something else in the
     * order of the student.
     */
    public function testStudentRemovedBySchoolDoesNotComeBackWhenEditing(): void {
        $erik = $this->createOrder('90001', null)->getId();
        $lena = $this->createOrder('90002', '90001')->getId();

        $this->submitEditForm($lena, [ 'order[iban]' => self::OTHER_IBAN ]);

        self::assertResponseRedirects();
        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    /**
     * A student may be assigned to the accounts of both parents. The orders of an account stay consistent, regardless of
     * which of them changes one.
     */
    public function testOrdersPlacedByOtherParentAreUpdated(): void {
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001');
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ?', [ 'api@example.com' ]);

        $this->removeOrder($lena);

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    /**
     * A sibling removed from an order is removed from the order of that sibling as well, so that it does not come back
     * and the ticket of the sibling is assigned again.
     */
    public function testSiblingRemovedFromOrderIsRemovedFromOrderOfSibling(): void {
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001')->getId();
        $this->assertSame('2. Kind', $this->em()->find(Order::class, $lena)->getTicket()->getName());

        $this->submitEditFormWithoutSiblings($erik);

        self::assertResponseRedirects();
        $this->assertSame([ ], $this->siblingsAtSchool($erik));
        $this->assertSame([ ], $this->siblingsAtSchool($lena));
        $this->assertSame('1. Kind', $this->em()->find(Order::class, $lena)->getTicket()->getName());
    }

    public function testSiblingRemovedFromOrderPlacedByOtherAccountIsKept(): void {
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001')->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ? WHERE id = ?', [ 'admin@example.com', $lena ]);

        $this->submitEditFormWithoutSiblings($erik);

        self::assertResponseRedirects();
        $this->assertSame([ '90001' ], $this->siblingsAtSchool($lena));
    }

    /**
     * The school may have listed the student in the order of the sibling only.
     */
    public function testRemovedOrderIsRemovedFromOrderOfSiblingItDoesNotList(): void {
        $other = $this->createOrder('90001', '90002', '-2 years', 2025)->getId();
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', null);

        $this->removeOrder($lena);

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
        $this->assertSame([ '90002' ], $this->siblingsAtSchool($other));
    }

    public function testRemovedOrderIsRemovedFromOrderOfSibling(): void {
        $erik = $this->createOrder('90001', '90002')->getId();
        $lena = $this->createOrder('90002', '90001');

        $this->removeOrder($lena);

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    /**
     * Changing one order may change those of the siblings, which parents would not notice otherwise.
     */
    public function testParentsSeeWhichOrdersOfSiblingsChanged(): void {
        $erik = $this->createOrder('90001', null)->getId();

        $this->submitPlaceForm('90002');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.bs-callout-info', 'Die Bestellung von Erik wurde angepasst.');

        $lena = $this->em()->getRepository(Order::class)->findOneBy([ 'firstname' => 'Lena' ]);
        $this->submitEditForm($lena->getId(), [ 'order[iban]' => self::OTHER_IBAN ]);
        $this->client->followRedirect();
        self::assertSelectorTextNotContains('body', 'wurde angepasst');

        $this->submitEditFormWithoutSiblings($erik);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.bs-callout-info', 'Die Bestellung von Lena wurde angepasst.');
    }

    public function testRemovingOrderNamesChangedOrdersOfSiblings(): void {
        $this->createOrder('90001', '90002');

        $this->removeOrder($this->createOrder('90002', '90001'));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.bs-callout-info', 'Die Bestellung von Erik wurde angepasst.');
    }

    public function testInvalidIbanIsReported(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[iban]' => 'DE00370400440532013000' ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="order"]', '(IBAN)');
        $this->assertSame(self::IBAN, $this->decrypt($this->fetchOrderRow($id)['encrypted_iban']));
    }

    public function testEmptyIbanIsReported(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[iban]' => '' ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[name="order"]', 'nicht leer');
        $this->assertSame(self::IBAN, $this->decrypt($this->fetchOrderRow($id)['encrypted_iban']));
    }

    public function testEditOrderWithoutChangingIban(): void {
        $id = $this->createOrder()->getId();
        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];

        $this->submitEditForm($id, [ 'order[depositorFirstname]' => 'Erwin' ]);

        $row = $this->fetchOrderRow($id);
        self::assertResponseRedirects(sprintf('/orders/%s', $row['uuid']));
        $this->assertSame('Erwin', $row['depositor_firstname']);
        $this->assertSame($encryptedIban, $row['encrypted_iban']);
        $this->assertSame('eltern@example.com', $row['updated_by']);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', self::IBAN_PREVIEW);
    }

    /**
     * The check of the IBAN ignores spaces of any kind, so the stored IBAN must not contain any either.
     */
    public function testIbanIsStoredWithoutSpacesOfAnyKind(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[iban]' => "de02\u{00A0}1203\u{202F}0000\u{200B}0000 2020 51" ]);

        self::assertResponseRedirects();
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($this->fetchOrderRow($id)['encrypted_iban']));
    }

    /**
     * Ticket and fare level stay as ordered, unless data they depend on changes.
     */
    public function testEditingIbanKeepsTicketAndFareLevel(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $row = $this->fetchOrderRow($id);

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);
        self::assertResponseRedirects();

        $changedRow = $this->fetchOrderRow($id);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($changedRow['encrypted_iban']));
        $this->assertSame($row['ticket_id'], $changedRow['ticket_id']);
        $this->assertSame($row['fare_level_id'], $changedRow['fare_level_id']);
    }

    /**
     * Editing an order keeps the data of the child it was placed with, so a move reaches only the next order. This also
     * holds for stop and public school, which the school may have corrected in the order itself.
     */
    public function testEditingOrderKeepsDataOfChild(): void {
        $id = $this->createOrder()->setBusCompanyCustomerId('K-1')->getId();
        $this->em()->flush();
        $before = $this->fetchOrderRow($id);
        $stop = new Stop()->setExternalId('S2')->setName('Alsdorf Markt')->setLatitude(50.87)->setLongitude(6.17);
        $this->em()->persist($stop);
        $this->assignPrimarySchoolAsPublicSchool('90001');
        $this->findStudent('90001')->setFirstname('Erich')->setPlz(52477)->setCity('Alsdorf')->setBusCompanyCustomerId('K-4711')
            ->setStop($stop)->setConfirmedDistanceToPublicSchool(2.5)->setConfirmedDistanceToSchool(1.5);
        $this->em()->flush();

        $this->submitEditForm($id, [ ]);
        self::assertResponseRedirects();

        $row = $this->fetchOrderRow($id);
        $columns = [ 'firstname', 'plz', 'city', 'bus_company_customer_id', 'stop_id', 'public_school_id', 'confirmed_distance_to_school', 'confirmed_distance_to_public_school', 'ticket_id', 'fare_level_id' ];
        foreach($columns as $column) {
            $this->assertSame($before[$column], $row[$column], $column);
        }
    }

    /**
     * An order takes over the postal code of the student, which the import leaves empty if it is unknown.
     */
    public function testOrderFormOpensForChildWithoutPostalCode(): void {
        $this->findStudent('90001')->setPlz(null);
        $this->em()->flush();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));

        self::assertResponseIsSuccessful();
    }

    /**
     * Parents cannot enter the house number of the child, so a missing one must not keep them from saving the order.
     */
    public function testOrderOfChildWithoutHouseNumberCanBeEdited(): void {
        $id = $this->createOrder()->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET house_number = \'\' WHERE id = ?', [ $id ]);
        $this->em()->getConnection()->executeStatement('UPDATE student SET house_number = \'\'');
        $this->em()->clear();

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);

        self::assertResponseRedirects();
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($this->fetchOrderRow($id)['encrypted_iban']));
    }

    /**
     * Only the profile may have a customer ID assigned later, so parents see that one. A distance
     * nobody has confirmed is not zero.
     */
    public function testOrderShowsWhatIsMissingInIt(): void {
        $this->findStudent('90001')->setBusCompanyCustomerId('K-4711');
        $this->em()->flush();
        $order = $this->createOrder()->setConfirmedDistanceToPublicSchool(0);
        $this->em()->flush();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s', $order->getUuid()));

        self::assertSelectorTextContains('body', 'K-4711');
        self::assertSelectorTextContains('body', '5.1 km');
        self::assertSelectorTextNotContains('body', ' 0 km');
    }

    /**
     * Parents see the data of the child the order was placed with, and that changes of the profile do not reach it.
     */
    public function testOrderShowsDataOfOrder(): void {
        $order = $this->createOrder()->setStreet('Bestellweg')->setBusCompanyCustomerId('K-1');
        $this->findStudent('90001')->setStreet('Neue Strasse')->setBusCompanyCustomerId('K-4711');
        $this->em()->flush();

        $this->login('eltern@example.com');
        foreach([ '/orders/%s', '/orders/%s/edit' ] as $page) {
            $this->client->request('GET', sprintf($page, $order->getUuid()));

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', 'Bestellweg');
            self::assertSelectorTextNotContains('body', 'Neue Strasse');
            self::assertSelectorTextContains('body', 'K-1');
            self::assertSelectorTextNotContains('body', 'K-4711');
            self::assertSelectorTextContains('body', 'wenden Sie sich dafür an das Sekretariat');
        }

        $this->client->request('GET', sprintf('/profile/%s', $order->getStudent()->getUuid()));
        self::assertSelectorTextContains('body', 'Bestehende Bestellungen ändert auf Wunsch das Sekretariat.');
    }

    /**
     * The fare level depends on the city only. A change of the siblings keeps the one the school has chosen.
     */
    public function testChangeOfSiblingsKeepsFareLevel(): void {
        $id = $this->createOrder()->getId();
        $this->assignOtherTicketAndFareLevel($id);
        $before = $this->fetchOrderRow($id);

        $this->submitEditForm($id, [ 'order[siblings][0][firstname]' => 'Lena-Marie' ]);
        self::assertResponseRedirects();

        $this->assertSame($before['fare_level_id'], $this->fetchOrderRow($id)['fare_level_id']);
    }

    /**
     * A correction the school makes in the order stays when parents edit the order afterwards. Apart from what parents
     * enter themselves, all data of the order stays as corrected.
     */
    public function testCorrectionBySchoolStaysWhenParentsEditOrder(): void {
        $id = $this->createOrder()->getId();
        $school = $this->assignPrimarySchoolAsPublicSchool('90002');
        $stop = new Stop()->setExternalId('S2')->setName('Alsdorf Markt')->setLatitude(50.87)->setLongitude(6.17);
        $this->em()->persist($stop);
        $this->em()->flush();

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', sprintf('/admin/order/%d/edit', $id));
        $form = $crawler->filter('form[name="Order"]')->form();
        $form->disableValidation();
        $form['Order[street]'] = 'Berichtigte Strasse';
        $form['Order[stop]'] = (string)$stop->getId();
        $form['Order[publicSchool][autocomplete]'] = (string)$school->getId();
        $form['Order[confirmedDistanceToSchool]'] = '7,25';
        $form['Order[confirmedDistanceToPublicSchool]'] = '1,5';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $corrected = $this->fetchOrderRow($id);

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);
        self::assertResponseRedirects();

        $row = $this->fetchOrderRow($id);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($row['encrypted_iban']));
        $enteredByParents = [ 'iban', 'encrypted_iban', 'confirmations', 'updated_at', 'updated_by', 'account_changed_at', 'account_changed_via', 'account_changed_by' ];
        foreach(array_diff(array_keys($corrected), $enteredByParents) as $column) {
            $this->assertSame($corrected[$column], $row[$column], $column);
        }
        $this->assertSame([ 'Berichtigte Strasse', $stop->getId(), $school->getId(), 7.3, 1.5 ], [ $row['street'], $row['stop_id'], $row['public_school_id'], $row['confirmed_distance_to_school'], $row['confirmed_distance_to_public_school'] ]);
    }

    public function testEditOrderWithNewIban(): void {
        $id = $this->createOrder()->getId();

        $this->submitEditForm($id, [ 'order[iban]' => self::OTHER_IBAN ]);

        $row = $this->fetchOrderRow($id);
        self::assertResponseRedirects(sprintf('/orders/%s', $row['uuid']));
        $this->assertSame(self::OTHER_IBAN_PREVIEW, $row['iban']);
        $this->assertSame(self::OTHER_IBAN, $this->decrypt($row['encrypted_iban']));
    }

    public function testRemoveOrder(): void {
        $order = $this->createOrder();

        $this->removeOrder($order);

        $this->assertSame(0, $this->em()->getRepository(Order::class)->count());
    }

    public function testOrderOfOtherParentsCannotBeEdited(): void {
        $uuid = $this->createOrder()->getUuid();

        $this->login('api@example.com');
        $this->client->request('GET', sprintf('/orders/%s/edit', $uuid));
        self::assertResponseRedirects('http://localhost/orders');
    }

    public function testOrderOfOtherParentsIsNotShown(): void {
        $uuid = $this->createOrder()->getUuid();

        $this->login('api@example.com');
        $this->client->request('GET', sprintf('/orders/%s', $uuid));
        self::assertResponseRedirects('http://localhost/orders');

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s', $uuid));
        self::assertResponseIsSuccessful();
    }

    public function testOrderCannotBePlacedForStudentOfOtherParents(): void {
        $student = $this->findStudent('90002');
        $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'eltern@example.com' ])->removeAssociatedBorrower($student);
        $this->em()->flush();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/place/%s', $student->getUuid()));
        self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function changingPages(): iterable {
        yield 'edit' => [ 'edit' ];
        yield 'remove' => [ 'remove' ];
    }

    /**
     * Orders of previous school years can only be viewed, even while the window is open.
     */
    #[DataProvider('changingPages')]
    public function testOrderOfPreviousSchoolYearCannotBeChanged(string $page): void {
        $previous = $this->createOrder(createdAt: '-1 year', schoolYear: 2025)->getUuid();
        $current = $this->createOrder('90002', '90001')->getUuid();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s/%s', $previous, $page));
        self::assertResponseRedirects('http://localhost/orders');

        $this->client->request('GET', sprintf('/orders/%s', $previous));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/orders/%s/%s', $current, $page));
        self::assertResponseIsSuccessful();
    }

    /**
     * An order placed while the window is open may belong to another school year, for example when the school adds a
     * late order for the running school year. Parents can only view it.
     */
    #[DataProvider('changingPages')]
    public function testOrderOfOtherSchoolYearPlacedInWindowCannotBeChanged(string $page): void {
        $uuid = $this->createOrder(schoolYear: 2025)->getUuid();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s/%s', $uuid, $page));
        self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * An order of the school year parents order for can be changed while the window is open, even if it was placed
     * before.
     */
    #[DataProvider('changingPages')]
    public function testOrderOfSchoolYearPlacedBeforeWindowCanBeChanged(string $page): void {
        $uuid = $this->createOrder(createdAt: '-1 year')->getUuid();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s/%s', $uuid, $page));
        self::assertResponseIsSuccessful();
    }

    /**
     * Parents may change an order only while the window is open.
     */
    #[DataProvider('changingPages')]
    public function testOrderOfSchoolYearCannotBeChangedAfterWindow(string $page): void {
        $uuid = $this->createOrder()->getUuid();
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(OrderSettings::class)->windowEnd = new DateTime('yesterday');
        $settingsManager->save();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/%s/%s', $uuid, $page));
        self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * The form takes the data of an order of a sibling for the same school year, but not of another school year.
     */
    public function testDataIsTakenFromOrderOfSiblingForSameSchoolYear(): void {
        $lena = $this->createOrder('90002', null, schoolYear: 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET depositor_firstname = ? WHERE id = ?', [ 'Erwin', $lena ]);
        $this->em()->clear();

        $this->assertNotSame('Erwin', $this->fetchDepositorFirstnameOfPlaceForm('90001'));

        $this->em()->getConnection()->executeStatement('UPDATE `order` SET school_year = 2026, created_at = ? WHERE id = ?', [ new DateTime('-1 year')->format('Y-m-d H:i:s'), $lena ]);
        $this->em()->clear();

        $this->assertSame('Erwin', $this->fetchDepositorFirstnameOfPlaceForm('90001'));
    }

    public function testRemovedOrderIsNotRemovedFromOrderOfSiblingForOtherSchoolYear(): void {
        $erik = $this->createOrder('90001', '90002', schoolYear: 2025)->getId();
        $lena = $this->createOrder('90002', '90001');

        $this->removeOrder($lena);

        $this->assertSame([ '90002' ], $this->siblingsAtSchool($erik));
    }

    /**
     * A student may have orders of two school years, which parents tell apart by the school year.
     */
    public function testParentsSeeSchoolYearOfEachOrder(): void {
        $previous = $this->createOrder('90001', null, '-1 year', 2025)->getUuid();
        $this->createOrder('90001', null);

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', '/orders');
        $items = $crawler->filter('.list-group-item')->each(fn($item) => preg_replace('/\s+/', ' ', $item->text()));
        $this->assertCount(2, $items);
        $this->assertStringContainsString('Schuljahr 2026/27', $items[0]);
        $this->assertStringContainsString('Schuljahr 2025/26', $items[1]);

        $this->client->request('GET', sprintf('/orders/%s', $previous));
        self::assertSelectorTextContains('body', '2025/26');
    }

    /**
     * A student gets one order per school year, regardless of when the order was placed.
     */
    public function testOrderOfOtherSchoolYearDoesNotPreventOrder(): void {
        $this->createOrder('90001', null, schoolYear: 2025);

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();
    }

    public function testOrderOfSchoolYearPlacedBeforeWindowPreventsOrder(): void {
        $this->createOrder('90001', null, '-1 year');

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * Only the order of a sibling for the same school year lists the student.
     */
    public function testOrderOfSiblingForOtherSchoolYearIsNotChanged(): void {
        $erik = $this->createOrder('90001', null, schoolYear: 2025)->getId();

        $this->submitPlaceForm('90002');

        $this->assertSame([ ], $this->siblingsAtSchool($erik));
    }

    private function submitPlaceForm(string $externalId, bool $removeSiblings = false): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent($externalId)->getUuid()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form([
            'order[depositorFirstname]' => 'Erika',
            'order[depositorLastname]' => 'Mustermann',
            'order[depositorBirthday]' => '1980-01-01',
            'order[depositorStreet]' => 'Lindenweg',
            'order[depositorHouseNumber]' => '4',
            'order[depositorPlz]' => '52146',
            'order[depositorCity]' => 'Würselen',
            'order[depositorCountry]' => (string)$this->em()->getRepository(Country::class)->findOneBy([ 'isoCode' => 'DE' ])->getId(),
            'order[depositorPhoneNumber]' => '02405 1234567',
            'order[depositorEmail]' => 'erika@example.com',
            'order[iban]' => self::IBAN
        ]);

        foreach(array_keys($form->all()) as $name) {
            if($removeSiblings && str_starts_with($name, 'order[siblings]')) {
                $form->remove($name);
            } elseif(str_ends_with($name, '[confirm]')) {
                $form[$name]->tick();
            }
        }

        $this->client->submit($form);
        self::assertResponseRedirects('/orders');
        $this->em()->clear();
    }

    /**
     * @return string[]
     */
    private function siblingsAtSchool(int $id): array {
        $this->em()->clear();

        return array_values(array_filter($this->em()->find(Order::class, $id)->getSiblings()->map(fn(StudentSibling $sibling) => $sibling->getStudentAtSchool()?->getExternalId())->toArray()));
    }

    private function fetchDepositorFirstnameOfPlaceForm(string $externalId): string|null {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent($externalId)->getUuid()));
        self::assertResponseIsSuccessful();

        return $crawler->filter('form[name="order"]')->form()['order[depositorFirstname]']->getValue();
    }

    private function removeOrder(Order $order): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/remove', $order->getUuid()));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="confirm"]')->form();
        $form['confirm[group_general][confirm]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/orders');
    }

    private function submitEditFormWithSibling(int $id, string $externalId): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $this->fetchOrderRow($id)['uuid']));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form();
        $form['order[confirm]']->tick();

        $sibling = $this->findStudent($externalId);
        $values = $form->getPhpValues();
        $values['order']['siblings'] = [
            [
                'studentAtSchool' => (string)$sibling->getId(),
                'firstname' => $sibling->getFirstname(),
                'lastname' => $sibling->getLastname(),
                'birthday' => $sibling->getBirthday()->format('Y-m-d'),
                'confirm' => '1'
            ]
        ];
        $this->client->request('POST', $form->getUri(), $values);
    }

    private function submitEditFormWithoutSiblings(int $id): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/orders/%s/edit', $this->fetchOrderRow($id)['uuid']));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="order"]')->form();
        foreach(array_keys($form->all()) as $name) {
            if(str_starts_with($name, 'order[siblings]')) {
                $form->remove($name);
            }
        }
        $form['order[confirm]']->tick();
        $this->client->submit($form);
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
}
