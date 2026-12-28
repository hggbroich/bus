<?php

namespace App\Repository;

use App\Entity\PaymentInterval;
use Override;

class PaymentIntervalRepository extends AbstractRepository implements PaymentIntervalRepositoryInterface {

    #[Override]
    public function findAll(): array {
        return $this->em->getRepository(PaymentInterval::class)->findAll();
    }
}
