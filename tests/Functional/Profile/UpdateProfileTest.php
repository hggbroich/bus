<?php

namespace App\Tests\Functional\Profile;

use App\Entity\School;
use App\Profile\ProfileCompleteChecker;
use App\Settings\ProfileSettings;
use App\Tests\Functional\FunctionalTestCase;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Form;

class UpdateProfileTest extends FunctionalTestCase {

    public function testList(): void {
        $this->login('eltern@example.com');
        $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Erik');
    }

    /**
     * @return iterable<string, array{float, float, bool}>
     */
    public static function distances(): iterable {
        yield 'entered by parents' => [ 6.2, 0.0, true ];
        yield 'confirmed by school only' => [ 0.0, 6.2, true ];
        yield 'missing' => [ 0.0, 0.0, false ];
    }

    #[DataProvider('distances')]
    public function testDistanceToSchoolIsRequired(float $distance, float $confirmedDistance, bool $isComplete): void {
        $student = $this->findStudent('90001')
            ->setDistanceToSchool($distance)
            ->setConfirmedDistanceToSchool($confirmedDistance);

        $this->assertSame($isComplete, self::getContainer()->get(ProfileCompleteChecker::class)->isProfileCompletedByParents($student));
    }

    #[DataProvider('distances')]
    public function testDistanceToPublicSchoolIsRequired(float $distance, float $confirmedDistance, bool $isComplete): void {
        $student = $this->findStudent('90001')
            ->setDistanceToPublicSchool($distance)
            ->setConfirmedDistanceToPublicSchool($confirmedDistance);

        $this->assertSame($isComplete, self::getContainer()->get(ProfileCompleteChecker::class)->isProfileCompletedByParents($student));
    }

    public function testConfirmedDistanceIsResetIfParentsChangeDistance(): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="student"]')->form([ 'student[distanceToSchool]' => '3,4' ]));
        self::assertResponseRedirects();

        $student = $this->findStudent('90001');
        $this->assertSame(3.4, $student->getDistanceToSchool());
        $this->assertSame(0.0, $student->getConfirmedDistanceToSchool());
        $this->assertSame(6.2, $student->getConfirmedDistanceToPublicSchool());
        $this->assertSame('eltern@example.com', $student->getUpdatedBy());
    }

    /**
     * The browser allows one decimal place only. A distance which is the same after rounding keeps its confirmation.
     */
    public function testDistancesOfParentsAreRounded(): void {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        self::assertSelectorExists('input[name="student[distanceToSchool]"][value="5,1"][pattern="[0-9]+([.,][0-9])?"][title^="Höchstens eine Stelle"]');

        $this->client->submit($crawler->filter('form[name="student"]')->form([
            'student[distanceToSchool]' => '5,14',
            'student[distanceToPublicSchool]' => '3,46'
        ]));
        self::assertResponseRedirects();

        $student = $this->findStudent('90001');
        $this->assertSame([ 5.1, 5.1 ], [ $student->getDistanceToSchool(), $student->getConfirmedDistanceToSchool() ]);
        $this->assertSame([ 3.5, 0.0 ], [ $student->getDistanceToPublicSchool(), $student->getConfirmedDistanceToPublicSchool() ]);
    }

    /**
     * Parents may have the form open while the school changes the student. Saving it must not undo the change.
     */
    public function testOutdatedFormIsNotSaved(): void {
        $form = $this->openForm();
        $this->em()->getConnection()->executeStatement('UPDATE student SET stop_id = NULL, distance_to_school = 7.1, confirmed_distance_to_school = 7.1 WHERE external_id = \'90001\'');
        $before = $this->fetchStudentRow();

        $this->client->submit($form);

        self::assertResponseRedirects(sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        $this->assertSame($before, $this->fetchStudentRow());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ihre Eingaben wurden nicht gespeichert.');
        $this->assertSame('7,1', $crawler->filter('input[name="student[distanceToSchool]"]')->attr('value'));
    }

    /**
     * The school cannot change the student between the comparison of the checksum and saving.
     */
    public function testStudentIsLockedWhileParentsSave(): void {
        $form = $this->openForm();
        $listener = new class($this->connectAsSchool()) {

            public bool|null $isLocked = null;

            public function __construct(private readonly Connection $school) { }

            public function onFlush(): void {
                try {
                    $this->school->executeStatement('UPDATE student SET stop_id = NULL WHERE external_id = \'90001\'');
                    $this->isLocked = false;
                } catch(LockWaitTimeoutException) {
                    $this->isLocked ??= true;
                }
            }
        };
        $this->em()->getEventManager()->addEventListener(Events::onFlush, $listener);

        $this->client->submit($form);

        self::assertResponseRedirects('/profile');
        $this->assertTrue($listener->isLocked);
        $this->assertSame(3.4, (float)$this->fetchStudentRow()['distance_to_school']);
    }

    /**
     * Parents may try again if the school saves a change of the student at the same moment.
     */
    public function testParentsLearnThatStudentIsLocked(): void {
        $form = $this->openForm();
        $before = $this->fetchStudentRow();
        $school = $this->connectAsSchool();
        $school->beginTransaction();
        $school->executeStatement('UPDATE student SET stop_id = NULL WHERE external_id = \'90001\'');
        $this->em()->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->client->submit($form);
        $school->rollBack();

        self::assertResponseRedirects(sprintf('/profile/%s', $before['uuid']));
        $this->assertSame($before, $this->fetchStudentRow());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Bitte versuchen Sie es gleich noch einmal.');
    }

    public function testConfirmedDistanceIsResetIfParentsChangePublicSchool(): void {
        $school = new School()->setSchoolNumber(990005)->setName('Gymnasium Alsdorf')->setAddress('Schulweg 5')->setCity('Alsdorf');
        $this->em()->persist($school);
        $this->em()->flush();

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        $this->client->submit($crawler->filter('form[name="student"]')->form([ 'student[publicSchool]' => (string)$school->getId() ]));
        self::assertResponseRedirects();

        $student = $this->findStudent('90001');
        $this->assertSame($school->getId(), $student->getPublicSchool()->getId());
        $this->assertSame(0.0, $student->getConfirmedDistanceToPublicSchool());
        $this->assertNotSame(0.0, $student->getConfirmedDistanceToSchool());
    }

    /**
     * @return iterable<string, bool[]>
     */
    public static function publicGymnasium(): iterable {
        yield 'public gymnasium' => [ true ];
        yield 'other school' => [ false ];
    }

    /**
     * Parents have to correct a school which is no public gymnasium, even if its distance is confirmed.
     */
    #[DataProvider('publicGymnasium')]
    public function testConfirmedPublicSchoolIsLockedOnlyIfValid(bool $isPublicGymnasium): void {
        if(!$isPublicGymnasium) {
            $this->assignPrimarySchoolAsPublicSchool('90001');
        }

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(ProfileSettings::class);
        $settings->lockPublicSchoolIfDistanceIsConfirmed = true;
        $settings->lockDistanceToPublicSchoolIfConfirmed = true;
        $settingsManager->save();

        $this->login('eltern@example.com');
        $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));

        self::assertSelectorCount($isPublicGymnasium ? 1 : 0, 'select[name="student[publicSchool]"][disabled]');
        self::assertSelectorCount($isPublicGymnasium ? 1 : 0, 'input[name="student[distanceToPublicSchool]"][disabled]');
    }

    public function testProfileWithOtherSchoolThanPublicGymnasiumIsIncomplete(): void {
        $this->assignPrimarySchoolAsPublicSchool('90001');

        $this->login('eltern@example.com');
        $this->client->request('GET', '/profile');
        self::assertSelectorTextContains('body', 'kein öffentliches Gymnasium');

        $this->client->request('GET', sprintf('/orders/place/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseRedirects('http://localhost/orders');
    }

    /**
     * Only public gymnasiums count as nearest public school. Schools imported before their school form was known stay
     * selectable until the next import of the schools.
     */
    public function testOnlyPublicGymnasiumsCanBeChosenAsPublicSchool(): void {
        $withoutSchoolForm = new School()->setSchoolNumber(990005)->setName('Gymnasium ohne Schulform')->setAddress('Schulweg 5')->setCity('Alsdorf');
        $this->em()->persist(new School()->setSchoolNumber(990003)->setName('Grundschule Alsdorf')->setAddress('Schulweg 3')->setCity('Alsdorf')->setSchoolForm('02')->setIsPublic(true));
        $this->em()->persist(new School()->setSchoolNumber(990004)->setName('Privatgymnasium Alsdorf')->setAddress('Schulweg 4')->setCity('Alsdorf')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(false));
        $this->em()->persist($withoutSchoolForm);
        $this->em()->flush();

        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        self::assertResponseIsSuccessful();

        $schools = $crawler->filter('select[name="student[publicSchool]"] option[value!=""]')->each(fn($option) => $option->attr('value'));
        $this->assertSame([ (string)$withoutSchoolForm->getId(), (string)$this->findStudent('90001')->getPublicSchool()->getId() ], $schools);
    }

    private function openForm(): Form {
        $this->login('eltern@example.com');
        $crawler = $this->client->request('GET', sprintf('/profile/%s', $this->findStudent('90001')->getUuid()));
        $this->em()->clear();
        $this->client->disableReboot(); // keeps the connection and its listeners

        return $crawler->filter('form[name="student"]')->form([ 'student[distanceToSchool]' => '3,4' ]);
    }

    private function connectAsSchool(): Connection {
        $connection = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        return $connection;
    }

    private function fetchStudentRow(): array {
        return $this->em()->getConnection()->fetchAssociative('SELECT * FROM student WHERE external_id = \'90001\'');
    }
}
