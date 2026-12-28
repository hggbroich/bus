<?php

namespace App\Tests\Functional;

use App\Doctrine\Encryption\Encryptors\SodiumPublicKeyEncryptor;
use App\Entity\ApiAccessToken;
use App\Entity\City;
use App\Entity\Country;
use App\Entity\FareLevel;
use App\Entity\Gender;
use App\Entity\Order;
use App\Entity\PaymentInterval;
use App\Entity\School;
use App\Entity\Stop;
use App\Entity\Street;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\Entity\Ticket;
use App\Entity\TicketPaymentInterval;
use App\Entity\User;
use App\FareLevel\FareLevelSetter;
use App\Settings\AppSettings;
use App\Settings\OrderSettings;
use App\Tests\Fixtures\EncryptionKeys;
use App\Ticket\TicketManager;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Every test starts with the same, completely fictional data. The data is created in a kernel of its own, so that
 * a request loads everything from the database, as it does in production.
 */
abstract class FunctionalTestCase extends WebTestCase {

    protected const string IBAN = 'DE89370400440532013000';
    protected const string IBAN_PREVIEW = '******************3000';
    protected const string OTHER_IBAN = 'DE02120300000000202051';
    protected const string OTHER_IBAN_PREVIEW = '******************2051';

    protected const string API_TOKEN = 'token-for-tests';

    protected KernelBrowser $client;

    protected function setUp(): void {
        self::bootKernel();
        $this->removeAllData();
        $this->createData();
        self::ensureKernelShutdown();

        $this->client = self::createClient();
    }

    protected function em(): EntityManagerInterface {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function removeAllData(): void {
        $connection = self::getContainer()->get(Connection::class);

        if(!str_contains($connection->getDatabase(), '_test')) {
            throw new LogicException('Tests remove all data and thus must not use a database without suffix _test.');
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        foreach($connection->fetchFirstColumn('SHOW TABLES') as $table) {
            if($table !== 'doctrine_migration_versions') {
                $connection->executeStatement(sprintf('DELETE FROM `%s`', $table));
            }
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function createData(): void {
        $em = $this->em();
        $em->persist(new Country()->setName('Deutschland')->setIsoCode('DE'));

        foreach([ ['52146', 'Würselen', '1'], ['52477', 'Alsdorf', '2'] ] as [$plz, $name, $level]) {
            $city = new City()->setPlz($plz)->setName($name)->setFederalState('Nordrhein-Westfalen');
            $em->persist($city);
            $em->persist(new Street()->setCity($city)->setName('Lindenweg'));
            $em->persist(new FareLevel()->setCity($name)->setName(sprintf('Preisstufe %s', $level))->setLevel($level));
        }

        $school = new School()->setSchoolNumber(990001)->setName('Testgymnasium Würselen')->setAddress('Schulstraße 1')->setPlz(52146)->setCity('Würselen')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(false);
        $publicSchool = new School()->setSchoolNumber(990002)->setName('Testgymnasium Alsdorf')->setAddress('Schulstraße 2')->setPlz(52477)->setCity('Alsdorf')->setSchoolForm(School::GymnasiumSchoolForm)->setIsPublic(true);
        $em->persist($school);
        $em->persist($publicSchool);

        $stop = new Stop()->setExternalId('S1')->setName('Würselen Markt')->setLatitude(50.81)->setLongitude(6.13);
        $em->persist($stop);

        $paymentInterval = new PaymentInterval();
        $paymentInterval->name = 'monatlich';
        $em->persist($paymentInterval);

        foreach(['1. Kind', '2. Kind'] as $priority => $name) {
            $ticket = new Ticket()->setName($name)->setDescription(sprintf('Ticket %s', $name))->setPriority($priority)->setDefaultExternalId(sprintf('T%d', $priority));
            $ticket->addPaymentInterval(new TicketPaymentInterval()->setPaymentInterval($paymentInterval)->setExternalId(sprintf('T%dM', $priority)));
            $em->persist($ticket);
        }

        $erik = $this->createStudent('90001', 'Erik', 'Mustermann', '2012-03-04', Gender::Male, $paymentInterval, $stop, $publicSchool);
        $lena = $this->createStudent('90002', 'Lena', 'Mustermann', '2014-07-08', Gender::Female, $paymentInterval, $stop, $publicSchool);

        $parent = $this->createUser('eltern@example.com', [ 'ROLE_USER' ]);
        $parent->addAssociatedBorrower($erik);
        $parent->addAssociatedBorrower($lena);

        $this->createUser('admin@example.com', [ 'ROLE_USER', 'ROLE_ADMIN' ]);

        $em->persist(
            new ApiAccessToken()
                ->setUser($this->createUser('api@example.com', [ 'ROLE_USER' ]))
                ->setAccessToken(self::API_TOKEN)
                ->setDescription('Token für Tests')
        );
        $em->flush();

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->school = $school;
        $orderSettings->requiredStatusForOrder = [ '2' ];
        $orderSettings->schoolYear = 2026;
        $orderSettings->windowStart = new DateTime('today')->modify('-30 days');
        $orderSettings->windowEnd = new DateTime('today')->modify('+30 days');
        $orderSettings->effectiveDate = new DateTime('2026-08-01');
        $orderSettings->confirmations = [ 'Die Angaben sind **richtig**.' ];

        $appSettings = $settingsManager->get(AppSettings::class);
        $appSettings->schoolName = 'Gymnasium';
        $appSettings->toSchoolName = 'zum Gymnasium';
        $settingsManager->save();
    }

    private function createStudent(string $externalId, string $firstname, string $lastname, string $birthday, Gender $gender, PaymentInterval $paymentInterval, Stop $stop, School $publicSchool): Student {
        $student = new Student()
            ->setExternalId($externalId)
            ->setStatus('2')
            ->setFirstname($firstname)
            ->setLastname($lastname)
            ->setEmail(sprintf('%s@example.com', strtolower($firstname)))
            ->setGrade('07A')
            ->setBirthday(new DateTime($birthday))
            ->setGender($gender)
            ->setStreet('Lindenweg')
            ->setHouseNumber('4')
            ->setPlz(52146)
            ->setCity('Würselen')
            ->setEntranceDate(new DateTime('2022-08-01'))
            ->setPaymentInterval($paymentInterval)
            ->setStop($stop)
            ->setPublicSchool($publicSchool)
            ->setDistanceToSchool(5.1)
            ->setConfirmedDistanceToSchool(5.1)
            ->setDistanceToPublicSchool(6.2)
            ->setConfirmedDistanceToPublicSchool(6.2);
        $student->setCreatedBy('tests');
        $this->em()->persist($student);

        return $student;
    }

    /**
     * @param string[] $roles
     */
    private function createUser(string $username, array $roles): User {
        $user = new User()
            ->setIdpIdentifier(Uuid::v4())
            ->setUsername($username)
            ->setEmail($username)
            ->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    /**
     * The order is loaded again after saving it, because the IBAN is only protected against being encrypted a second
     * time once the order was loaded from the database.
     */
    protected function createOrder(string $externalId = '90001', string|null $siblingExternalId = '90002', string $createdAt = 'now', int $schoolYear = 2026): Order {
        $student = $this->findStudent($externalId);

        $order = new Order()
            ->setStudent($student)
            ->setSchoolYear($schoolYear)
            ->setFirstname($student->getFirstname())
            ->setLastname($student->getLastname())
            ->setBirthday($student->getBirthday())
            ->setGender($student->getGender())
            ->setStreet($student->getStreet())
            ->setHouseNumber($student->getHouseNumber())
            ->setPlz($student->getPlz())
            ->setCity($student->getCity())
            ->setPaymentInterval($student->getPaymentInterval())
            ->setStop($student->getStop())
            ->setPublicSchool($student->getPublicSchool())
            ->setConfirmedDistanceToSchool(5.1)
            ->setConfirmedDistanceToPublicSchool(6.2)
            ->setDepositorFirstname('Erika')
            ->setDepositorLastname('Mustermann')
            ->setDepositorBirthday(new DateTime('1980-01-01'))
            ->setDepositorStreet('Lindenweg')
            ->setDepositorHouseNumber('4')
            ->setDepositorPlz(52146)
            ->setDepositorCity('Würselen')
            ->setDepositorCountry($this->em()->getRepository(Country::class)->findOneBy([ 'isoCode' => 'DE' ]))
            ->setDepositorPhoneNumber('+4924051234567')
            ->setDepositorEmail('erika@example.com')
            ->setIban(self::IBAN);

        if($siblingExternalId !== null) {
            $sibling = $this->findStudent($siblingExternalId);
            $order->addSibling(
                new StudentSibling()
                    ->setStudentAtSchool($sibling)
                    ->setFirstname($sibling->getFirstname())
                    ->setLastname($sibling->getLastname())
                    ->setBirthday($sibling->getBirthday())
            );
        }

        // The portal calculates ticket and fare level only for the school year parents order for. For other school years
        // the school chooses them, and the calculated values stand in for that choice.
        self::getContainer()->get(TicketManager::class)->assignTicket($order);
        self::getContainer()->get(FareLevelSetter::class)->setFareLevel($order);

        $order->setCreatedAt(new DateTime($createdAt));
        $order->setCreatedBy('eltern@example.com');

        $this->em()->persist($order);
        $this->em()->flush();
        $this->em()->clear();

        return $this->em()->find(Order::class, $order->getId());
    }

    protected function findStudent(string $externalId): Student {
        return $this->em()->getRepository(Student::class)->findOneBy([ 'externalId' => $externalId ]);
    }

    protected function login(string $username): void {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy([ 'username' => $username ]), 'main');
    }

    protected function decrypt(string $encryptedIban): string {
        return self::getContainer()->get(SodiumPublicKeyEncryptor::class)->decrypt($encryptedIban, EncryptionKeys::getOtherSecretKey());
    }

    /**
     * Assigns a primary school as nearest public school, as an import of distances may do.
     */
    protected function assignPrimarySchoolAsPublicSchool(string $externalId): School {
        $school = new School()->setSchoolNumber(990003)->setName('Grundschule Alsdorf')->setAddress('Schulweg 3')->setCity('Alsdorf')->setSchoolForm('02')->setIsPublic(true);
        $this->em()->persist($school);
        $this->findStudent($externalId)->setPublicSchool($school);
        $this->em()->flush();

        return $school;
    }

    /**
     * Simulates an order whose ticket and fare level were assigned with a configuration that has changed since. The
     * entity manager is cleared afterwards, so that it loads the changed order.
     */
    protected function assignOtherTicketAndFareLevel(int $id): void {
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET ticket_id = ?, fare_level_id = ? WHERE id = ?', [
            $this->em()->getRepository(Ticket::class)->findOneBy([ 'priority' => 1 ])->getId(),
            $this->em()->getRepository(FareLevel::class)->findOneBy([ 'city' => 'Alsdorf' ])->getId(),
            $id
        ]);
        $this->em()->clear();
    }

    /**
     * Lists a student as sibling at a primary school, as parents do before the student moves to this school.
     */
    protected function addAsSiblingAtOtherSchool(int $orderId, string $externalId): void {
        $school = new School()->setSchoolNumber(990004)->setName('Grundschule Würselen')->setAddress('Schulweg 4')->setCity('Würselen');
        $this->em()->persist($school);

        $student = $this->findStudent($externalId);
        $this->em()->find(Order::class, $orderId)->addSibling(
            new StudentSibling()
                ->setFirstname($student->getFirstname())
                ->setLastname($student->getLastname())
                ->setBirthday($student->getBirthday())
                ->setSchool($school)
        );
        $this->em()->flush();
        $this->em()->clear();
    }

    protected function setCheckWindow(string|null $start = '-1 day', string|null $end = '+1 day'): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->checkWindowStart = $start === null ? null : new DateTime($start);
        $orderSettings->checkWindowEnd = $end === null ? null : new DateTime($end);
        $settingsManager->save($orderSettings);
    }

    /**
     * The result of a check is stored, but it is no change of the order.
     */
    protected function assertOnlyCheckResultChanged(array $before, int $id): void {
        $after = $this->fetchOrderRow($id);
        $this->assertNotNull($after['last_checked_at'], 'The order was checked.');

        unset($before['is_incorrect'], $before['last_checked_at'], $after['is_incorrect'], $after['last_checked_at']);
        $this->assertSame($before, $after);
    }

    /**
     * Reads the order without Doctrine's identity map, so that tests see what is stored.
     *
     * @return array<string, mixed>
     */
    protected function fetchOrderRow(int $id): array {
        return $this->em()->getConnection()->fetchAssociative('SELECT * FROM `order` WHERE id = ?', [ $id ]);
    }

    /**
     * Ends the transaction as the database does when two changes block each other.
     */
    protected function createDeadlockListener(): object {
        return new class {

            public function preUpdate(PreUpdateEventArgs $eventArgs): void {
                $connection = $eventArgs->getObjectManager()->getConnection();
                $connection->executeStatement('ROLLBACK');
                $connection->executeStatement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213");
            }
        };
    }
}
