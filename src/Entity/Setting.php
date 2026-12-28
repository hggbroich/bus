<?php

namespace App\Entity;

use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable;
use Doctrine\ORM\Mapping as ORM;
use Jbtronics\SettingsBundle\Entity\AbstractSettingsORMEntry;

#[Auditable]
#[ORM\Entity]
class Setting extends AbstractSettingsORMEntry {
    use IdTrait;
}