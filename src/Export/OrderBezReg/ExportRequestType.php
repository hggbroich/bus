<?php

namespace App\Export\OrderBezReg;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

class ExportRequestType extends AbstractType {
    public function buildForm(FormBuilderInterface $builder, array $options): void {
        $builder
            ->add('delimiter', TextType::class, [
                'label' => 'Trennzeichen'
            ])
            ->add('status', TextType::class, [
                'label' => 'Status',
                'help' => 'Nur Schülerinnen und Schüler mit diesem Status werden beim Export berücksichtigt. Keine Mehrfachauswahl möglich.'
            ])
            ->add('schoolYear', IntegerType::class, [
                'label' => 'Schuljahr',
                'help' => 'Es werden nur Bestellungen dieses Schuljahrs berücksichtigt. Anzugeben ist das erste Jahr, also 2026 für das Schuljahr 2026/27.'
            ]);
    }
}
