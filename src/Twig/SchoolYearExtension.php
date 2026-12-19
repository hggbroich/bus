<?php

namespace App\Twig;

use App\UI\SchoolYearFormatter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class SchoolYearExtension extends AbstractExtension {
    public function __construct(private readonly SchoolYearFormatter $schoolYearFormatter) {

    }

    public function getFilters(): array {
        return [
            new TwigFilter('school_year', [$this, 'formatSchoolYear'])
        ];
    }

    public function formatSchoolYear(int $schoolYear): string {
        return $this->schoolYearFormatter->format($schoolYear);
    }
}
