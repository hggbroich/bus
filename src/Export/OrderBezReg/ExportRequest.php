<?php

namespace App\Export\OrderBezReg;

use Symfony\Component\Validator\Constraints as Assert;

class ExportRequest {
    #[Assert\NotBlank]
    #[Assert\Length(max: 1)]
    public string $delimiter = ';';

    #[Assert\NotBlank]
    public string $status = 'Aktive';

    /**
     * The first year of the school year, so 2026 stands for 2026/27. A student may have orders of two school years
     * placed in the same period, so the period cannot tell which order counts.
     */
    #[Assert\NotNull]
    #[Assert\Range(min: 2000, max: 2099)]
    public int|null $schoolYear = null;
}
