<?php

namespace App\Tests\Functional\Admin;

use App\Settings\ExportSettings;
use App\Settings\KeyValuePair;
use App\Settings\ValueDataType;
use App\Tests\Functional\FunctionalTestCase;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;

class ExportOrdersTest extends FunctionalTestCase {

    private const string HEADER = 'Externe_Nr;Produkt1;Preisstufe;Vorname;Nachname;GebDat;Geschlecht;Strasse;Hausnummer;Tel_Priv;IBAN;Kto_Vorname;Kto_GebDat;Kto_Land;Mandant';

    public function testOrders(): void {
        $id = $this->createOrder()->getId();

        $mandator = new KeyValuePair();
        $mandator->key = 'Mandant';
        $mandator->value = '12';
        $mandator->type = ValueDataType::Integer;

        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settings = $settingsManager->get(ExportSettings::class);
        $settings->studentIdPrefix = 'WUE-';
        $settings->additionalColumns = [ $mandator ];
        $settingsManager->save();

        $template = tempnam(sys_get_temp_dir(), 'orders');
        file_put_contents($template, self::HEADER . "\n");

        $csv = $this->submitExportForm('/admin/order/export', [ 'export_request[csv]' => $template ]);
        unlink($template);

        $encryptedIban = $this->fetchOrderRow($id)['encrypted_iban'];
        $this->assertSame([
            self::HEADER . ';Order_ID',
            sprintf('WUE-90001;T0M;1;Erik;Mustermann;04.03.2012;M;Lindenweg;4;+4924051234567;%s;Erika;01.01.1980;DE;12;%d', $encryptedIban, $id)
        ], $csv);
    }

    public function testSiblings(): void {
        $id = $this->createOrder()->getId();

        $this->assertSame([
            'Bestellung_ID;Bestellung_Schueler_ID;GK_Schueler_ID;GK_Schulnummer;GK_Vorname;GK_Nachname;GK_GebDatum',
            sprintf('%d;90001;90002;;Lena;Mustermann;08.07.2014', $id)
        ], $this->submitExportForm('/admin/order/export/siblings'));
    }

    public function testDistrictGovernment(): void {
        $this->createOrder();

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertCount(3, $csv);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * Only the order of the chosen school year counts, even if an order of another school year was placed at the same
     * time.
     */
    public function testDistrictGovernmentTakesOrderOfSchoolYear(): void {
        $this->createOrder(schoolYear: 2025);

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;;"Testgymnasium Alsdorf";990002', $csv[1]);

        $csv = $this->submitExportForm('/admin/order/export/bezreg', [ 'export_request[status]' => '2', 'export_request[schoolYear]' => '2025' ]);
        $this->assertSame('90001;6.2;5.1;"Würselen Markt";false;"1. Kind";"Testgymnasium Alsdorf";990002', $csv[1]);
    }

    /**
     * @param array<string, string> $values
     * @return string[]
     */
    private function submitExportForm(string $uri, array $values = [ ]): array {
        $this->login('admin@example.com');
        $crawler = $this->client->request('GET', $uri);

        $form = $crawler->filter('form[name="export_request"]')->form($values);
        if($form->has('export_request[startDate]')) {
            $form->setValues([
                'export_request[startDate]' => date('Y-m-d', strtotime('-1 day')),
                'export_request[endDate]' => date('Y-m-d', strtotime('+1 day'))
            ]);
        }
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');

        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        return explode("\n", trim(substr($csv, 3)));
    }
}
