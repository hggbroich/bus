<?php

namespace App\Repository;

use App\Entity\PaymentInterval;

interface PaymentIntervalRepositoryInterface {

    /**
     * @return PaymentInterval[]
     */
    public function findAll(): array;
}
