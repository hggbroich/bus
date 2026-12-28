<?php

namespace App\Tests\Functional\Order;

use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ContinuationPageTest extends FunctionalTestCase {

    /**
     * The school office must act for the orders which are not continued, so the page names them and the reason.
     */
    public function testRemainingOrdersAreShown(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $this->createOrder('90001', null);
        $lena = $this->createOrder('90002', null, schoolYear: 2025)->getId();
        $this->em()->getConnection()->executeStatement('UPDATE `order` SET created_by = ? WHERE id = ?', [ 'weg@example.com', $lena ]);
        $this->login('admin@example.com');

        $crawler = $this->client->click($this->client->request('GET', '/admin/order')->selectLink('Stand der Fortschreibung anzeigen')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#main', '1 von 2 Schülern mit einer Bestellung für 2025/26 haben schon eine für 2026/27.');
        $this->assertSame(
            [ [ 'Mustermann, Lena', 'nicht möglich', 'Das Konto, mit dem die Bestellung aufgegeben wurde, gibt es nicht mehr.' ] ],
            $crawler->filter('#main table tbody tr')->each(fn(Crawler $row): array => $row->filter('td')->each(fn(Crawler $cell): string => $cell->text()))
        );
        self::assertSelectorExists(sprintf('a[href*="/admin/order/%d/edit"]', $lena));
    }

    /**
     * An order left out on purpose must not look like one the continuation missed.
     */
    public function testIgnoredGradesAreNamed(): void {
        $this->createOrder('90001', null, schoolYear: 2025);
        $this->em()->getConnection()->executeStatement('UPDATE student SET grade = ?', [ '10A' ]);
        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', '/admin/order/continuation');
        $this->assertSame('möglich', $crawler->filter('#main table tbody td')->eq(1)->text());

        $crawler = $this->client->submit($crawler->selectButton('Anzeigen')->form([ 'excludeGrades' => '9B, 10A' ]));

        $this->assertStringContainsString('10A', $crawler->filter('#main table tbody td')->eq(2)->text());
        $this->assertSame('9B, 10A', $crawler->filter('#exclude-grades')->attr('value'));
    }
}
