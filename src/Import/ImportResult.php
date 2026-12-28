<?php

namespace App\Import;

readonly class ImportResult {
    /**
     * @param string[] $kept Names of entries that are missing in the source, but cannot be removed.
     */
    public function __construct(public int $added, public int $updated, public int $removed, public array $kept = [ ]) { }
}
