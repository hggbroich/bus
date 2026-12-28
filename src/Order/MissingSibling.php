<?php

namespace App\Order;

use App\Entity\Order;
use App\Entity\Student;

readonly class MissingSibling {

    /**
     * @param Order $order Order which does not list the student.
     */
    public function __construct(
        public Order $order,
        public Student $student
    ) { }
}
