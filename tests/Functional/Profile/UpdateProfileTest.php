<?php

namespace App\Tests\Functional\Profile;

use App\Profile\ProfileCompleteChecker;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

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
}
