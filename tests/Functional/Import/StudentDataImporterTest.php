<?php

namespace App\Tests\Functional\Import;

use App\Entity\School;
use App\Entity\User;
use App\Import\StudentData\ImportRequest;
use App\Import\StudentData\StudentDataImporter;
use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class StudentDataImporterTest extends FunctionalTestCase {

    /**
     * A confirmed distance belongs to the public school it was measured to, so a new school without a distance leaves
     * it unconfirmed.
     */
    public function testNewPublicSchoolWithoutDistanceResetsConfirmedDistance(): void {
        $school = $this->createSchool();

        $this->import(sprintf("Interne ID-Nummer;Öffentliche Schule;Distanz öffentliche Schule;Distanz Schule\n90001;%d;;\n", $school->getSchoolNumber()));

        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ $school->getId(), 0.0 ], [ $row['public_school_id'], $row['confirmed_distance_to_public_school'] ]);
    }

    public function testNewPublicSchoolWithDistanceKeepsDistanceOfFile(): void {
        $school = $this->createSchool();

        $this->import(sprintf("Interne ID-Nummer;Öffentliche Schule;Distanz öffentliche Schule;Distanz Schule\n90001;%d;3.5;\n", $school->getSchoolNumber()));

        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ $school->getId(), 3.5 ], [ $row['public_school_id'], $row['confirmed_distance_to_public_school'] ]);
    }

    public function testDistancesMayHaveDecimalComma(): void {
        $this->import("Interne ID-Nummer;Öffentliche Schule;Distanz öffentliche Schule;Distanz Schule\n90001;;2,3;3,4\n");

        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ 2.3, 2.3, 3.4, 3.4 ], [ $row['distance_to_public_school'], $row['confirmed_distance_to_public_school'], $row['distance_to_school'], $row['confirmed_distance_to_school'] ]);
    }

    public function testDistancesOfFileAreRounded(): void {
        $this->import("Interne ID-Nummer;Öffentliche Schule;Distanz öffentliche Schule;Distanz Schule\n90001;;2.34;3,46\n");

        $row = $this->fetchStudentRow('90001');
        $this->assertSame([ 2.3, 2.3, 3.5, 3.5 ], [ $row['distance_to_public_school'], $row['confirmed_distance_to_public_school'], $row['distance_to_school'], $row['confirmed_distance_to_school'] ]);
    }

    private function createSchool(): School {
        $school = new School()->setSchoolNumber(990005)->setName('Gymnasium Alsdorf')->setAddress('Schulweg 5')->setCity('Alsdorf');
        $this->em()->persist($school);
        $this->em()->flush();

        return $school;
    }

    private function import(string $csv): void {
        $path = tempnam(sys_get_temp_dir(), 'import');
        file_put_contents($path, $csv);

        // The import runs in the admin area.
        $admin = $this->em()->getRepository(User::class)->findOneBy([ 'username' => 'admin@example.com' ]);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        $request = new ImportRequest();
        $request->csv = new File($path);
        self::getContainer()->get(StudentDataImporter::class)->import($request);

        unlink($path);
    }

    private function fetchStudentRow(string $externalId): array {
        $this->em()->clear();

        return $this->em()->getConnection()->fetchAssociative('SELECT * FROM student WHERE external_id = ?', [ $externalId ]);
    }
}
