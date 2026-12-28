<?php

namespace App\Repository;

use App\Entity\Country;

interface CountryRepositoryInterface {

    /**
     * @return Country[]
     */
    public function findAll(): array;

    public function findOneByIsoCode(string $isoCode): ?Country;
}
