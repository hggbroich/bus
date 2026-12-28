<?php

namespace App\Form;

use App\Utils\DistanceUtils;
use Override;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\DataTransformer\NumberToLocalizedStringTransformer;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DistanceType extends NumberType {

    #[Override]
    public function configureOptions(OptionsResolver $resolver): void {
        parent::configureOptions($resolver);

        $resolver->setDefault('scale', 1);
    }

    /**
     * The transformer of the number type would round a very short distance to 0, which means that it is not confirmed.
     */
    #[Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void {
        $formatter = new NumberToLocalizedStringTransformer(1);
        $parser = new NumberToLocalizedStringTransformer();

        $builder->addViewTransformer(new CallbackTransformer(
            $formatter->transform(...),
            function(string|null $value) use($parser): float|null {
                $distance = $parser->reverseTransform($value ?? '');

                return $distance === null ? null : DistanceUtils::round($distance);
            }
        ));
    }

    /**
     * The browser points out a second decimal place, so nobody wonders about a rounded distance after saving.
     */
    #[Override]
    public function buildView(FormView $view, FormInterface $form, array $options): void {
        parent::buildView($view, $form, $options);

        $view->vars['attr'] += [
            'pattern' => '[0-9]+([.,][0-9])?',
            'title' => 'label.distance_format'
        ];
    }

    #[Override]
    public function getBlockPrefix(): string {
        return 'distance';
    }
}
