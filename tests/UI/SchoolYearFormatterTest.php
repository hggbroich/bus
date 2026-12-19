<?php

namespace App\Tests\UI;

use App\UI\SchoolYearFormatter;
use PHPUnit\Framework\TestCase;

class SchoolYearFormatterTest extends TestCase {

    public function testSchoolYearIsShownWithBothYears(): void {
        $formatter = new SchoolYearFormatter();

        $this->assertSame('2026/27', $formatter->format(2026));
        $this->assertSame('2099/00', $formatter->format(2099));
    }
}
