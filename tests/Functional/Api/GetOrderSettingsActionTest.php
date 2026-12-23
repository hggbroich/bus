<?php

namespace App\Tests\Functional\Api;

use App\Api\Checksum;
use App\Settings\OrderSettings;
use DateTime;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;

class GetOrderSettingsActionTest extends ApiTestCase {

    /**
     * The school calculates tickets and claims with the same rules as the portal.
     */
    public function testSettingsAreReadable(): void {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $orderSettings = $settingsManager->get(OrderSettings::class);
        $orderSettings->windowStart = new DateTime('2026-04-01');
        $orderSettings->windowEnd = new DateTime('2026-05-01');
        $orderSettings->minimumDistanceSekI = 3.5;
        $orderSettings->sekIIGrades = [ 'EF', 'Q1', 'Q2' ];
        $settingsManager->save();
        $school = $orderSettings->school;

        $this->assertSameJson([
            'schoolYear' => 2026,
            'windowStart' => $this->expectedDate('2026-04-01'),
            'windowEnd' => $this->expectedDate('2026-05-01'),
            'checkWindowStart' => null,
            'checkWindowEnd' => null,
            'effectiveDate' => $this->expectedDate('2026-08-01'),
            'legalAge' => 18,
            'minimumDistanceSekI' => 3.5,
            'minimumDistanceSekII' => null,
            'sekIIGrades' => [ 'EF', 'Q1', 'Q2' ],
            'requiredStatusForOrder' => [ '2' ],
            'followUpStrategy' => 'NrwStrategy',
            'assignmentStrategy' => 'BirthdayAssignmentStrategy',
            'school' => [
                'id' => $school->getId(),
                'uuid' => $school->getUuid(),
                'schoolNumber' => 990001,
                'name' => 'Testgymnasium Würselen',
                'address' => 'Schulstraße 1',
                'plz' => 52146,
                'city' => 'Würselen'
            ],
            'checksum' => self::getContainer()->get(Checksum::class)->forOrderSettings($orderSettings)
        ], $this->requestApi('/api/order-settings'));
    }
}
