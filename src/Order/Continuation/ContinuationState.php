<?php

namespace App\Order\Continuation;

enum ContinuationState: string {
    /** The student has an order for the new school year already. */
    case Ordered = 'ordered';

    /** The new order was deleted, so nobody wants it back. */
    case Done = 'done';

    /** The school does not want this order to be continued. */
    case Excluded = 'excluded';

    case Impossible = 'impossible';

    case Possible = 'possible';
}
