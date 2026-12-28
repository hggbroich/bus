<?php

namespace App\Order\Continuation;

use Symfony\Component\Validator\Constraints as Assert;

class ContinueOrdersRequest {

    /** @var string[] */
    #[Assert\All([
        new Assert\NotBlank
    ])]
    public array $excludeGrades = [ ];

    /**
     * Taken from the settings when the continuation starts, as the messages are handled later.
     */
    #[Assert\NotNull(message: 'Bitte zuerst das Bestellschuljahr in den Einstellungen festlegen.')]
    public int|null $schoolYear = null;

    /**
     * The school year shown when the page was opened. The settings may change before the form is sent, and the
     * continuation must not start for a school year nobody saw.
     */
    #[Assert\EqualTo(propertyPath: 'schoolYear', message: 'Das Bestellschuljahr wurde inzwischen geändert. Bitte die Seite neu aufrufen.')]
    public int|null $shownSchoolYear = null;

    /**
     * Without a list, all orders of the previous school year are continued.
     *
     * @var int[]|null
     */
    public array|null $orderIds = null;
}
