<?php

namespace App\Form\Type;

use App\Form\EventListener\NormalizerIbanListener;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class IbanType extends TextType {
    public function buildForm(FormBuilderInterface $builder, array $options): void {
        parent::buildForm($builder, $options);

        $builder
            ->addEventSubscriber(new NormalizerIbanListener());
    }

    public function configureOptions(OptionsResolver $resolver): void {
        parent::configureOptions($resolver);

        // An empty field is reported by validation instead of failing on the IBAN, which must not be null
        $resolver->setDefault('empty_data', '');
    }
}
