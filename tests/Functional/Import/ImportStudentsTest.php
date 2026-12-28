<?php

namespace App\Tests\Functional\Import;

use App\Entity\Gender;
use App\Entity\Order;
use App\Entity\Student;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ImportStudentsTest extends FunctionalTestCase {

    private const array Headers = [ 'Interne ID-Nummer', 'Vorname', 'Nachname', 'Klasse', 'E-Mail schulisch)', 'Straßenname', 'Hausnummer', 'Postleitzahl', 'Ortsname', 'Aufnahmedatum', 'Entlassdatum', 'Status', 'Geburtsdatum', 'Geschlecht' ];

    /**
     * Orders are needed for billing, so students who occur in one stay, but count as having left the school. The school
     * sees who that is.
     */
    public function testStudentsInOrdersAreNotRemoved(): void {
        $this->createOrder('90001', '90002');
        $this->findStudent('90002')->setFirstname('<em>Lena</em>');
        $this->createStudentWithoutOrder();

        $this->import([ '90004', 'Ida', 'Muster', '05A', 'ida@example.com', 'Lindenweg', '7', '52146', 'Würselen', '01.08.2026', '', '2', '01.02.2016', 'w' ]);

        $this->em()->clear();
        $students = array_map(fn(Student $student): array => [ $student->getExternalId(), $student->getStatus() ], $this->em()->getRepository(Student::class)->findBy([ ], [ 'externalId' => 'ASC' ]));
        $this->assertSame([ [ '90001', 'Abgänger' ], [ '90002', 'Abgänger' ], [ '90004', 'Aktive' ] ], $students);
        $this->assertCount(1, $this->em()->getRepository(Order::class)->findAll());

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '1 Schüler neu importiert, 0 Schüler aktualisiert und 1 Schüler gelöscht.');
        self::assertSelectorTextContains('body', '2 Schüler fehlen in der CSV-Datei');
        self::assertSelectorTextContains('body', 'Mustermann, Erik; Mustermann, <em>Lena</em>');
    }

    /**
     * New students often have no address yet. They must not stop the import of all others.
     */
    public function testStudentWithoutEmailIsImported(): void {
        $this->import([ '90004', 'Ida', 'Muster', '05A', '', 'Lindenweg', '7', '52146', 'Würselen', '01.08.2026', '', '2', '01.02.2016', 'w' ]);

        $this->em()->clear();
        $this->assertNull($this->findStudent('90004')->getEmail());
    }

    private function createStudentWithoutOrder(): void {
        $student = new Student()
            ->setExternalId('90003')
            ->setStatus('Abgänger')
            ->setFirstname('Max')
            ->setLastname('Muster')
            ->setEmail('max@example.com')
            ->setStreet('Lindenweg')
            ->setHouseNumber('9')
            ->setCity('Würselen')
            ->setBirthday(new DateTime('2008-01-01'))
            ->setGender(Gender::Male)
            ->setEntranceDate(new DateTime('2018-08-01'));
        $student->setCreatedBy('tests');
        $this->em()->persist($student);
        $this->em()->flush();
    }

    /**
     * @param string[] $record
     */
    private function import(array $record): void {
        $path = tempnam(sys_get_temp_dir(), 'import');
        file_put_contents($path, implode(';', self::Headers) . "\n" . implode(';', $record) . "\n");

        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/student/import');
        $form = $crawler->filter('form[name="import_request"]')->form();
        $form['import_request[remove]']->tick();

        $values = $form->getPhpValues();
        $this->client->request('POST', $form->getUri(), $values, [ 'import_request' => [ 'csv' => new UploadedFile($path, 'students.csv', 'text/csv', test: true) ] ]);
        self::assertResponseRedirects();
    }
}
