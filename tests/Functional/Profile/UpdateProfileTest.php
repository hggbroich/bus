<?php

namespace App\Tests\Functional\Profile;

use App\Tests\Functional\FunctionalTestCase;

class UpdateProfileTest extends FunctionalTestCase {

    public function testList(): void {
        $this->login('eltern@example.com');
        $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Erik');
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
