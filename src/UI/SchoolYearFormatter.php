<?php

namespace App\UI;

/**
 * A school year is stored by its first year only, but people know it as 2026/27.
 */
class SchoolYearFormatter {

    public function format(int $schoolYear): string {
        return sprintf('%d/%02d', $schoolYear, ($schoolYear + 1) % 100);
    }
}
