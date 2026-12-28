<?php

namespace App\Tests\Functional\Import;

use App\Entity\School;
use App\Import\Schools\SvwsGitHubSchoolsImporter;
use App\Repository\SchoolRepositoryInterface;
use App\Settings\ImportSettings;
use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The list of schools is the one of SVWS. Only the columns read by the importer are part of this fictional excerpt.
 */
class ImportSchoolsTest extends FunctionalTestCase {

    private const string CSV = <<<CSV
        SchulNr;ABez1;PLZ;Ort;Strasse;SF;OeffPri
        990011;Testgymnasium Herzogenrath;52134;Herzogenrath;Schulweg 1;20;1
        990012;Privatgymnasium Würselen;52146;Würselen;Schulweg 2;20;2
        990013;Grundschule Alsdorf;52477;Alsdorf;Schulweg 3;02;1
        CSV;

    public function testSchoolFormAndSponsorshipAreImported(): void {
        $importer = new SvwsGitHubSchoolsImporter(
            self::getContainer()->get(ImportSettings::class),
            self::getContainer()->get(SchoolRepositoryInterface::class),
            new MockHttpClient(new MockResponse(self::CSV))
        );
        $importer->import();

        $schools = $this->em()->getRepository(School::class);
        $this->assertTrue($schools->findOneBy([ 'schoolNumber' => 990011 ])->isPublicGymnasium());
        $this->assertFalse($schools->findOneBy([ 'schoolNumber' => 990012 ])->isPublicGymnasium());
        $this->assertFalse($schools->findOneBy([ 'schoolNumber' => 990013 ])->isPublicGymnasium());
    }
}
