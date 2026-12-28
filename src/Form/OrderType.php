<?php

namespace App\Form;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\StudentSibling;
use App\FareLevel\FareLevelSetter;
use App\Form\Type\IbanType;
use App\Form\Type\PhoneNumberType;
use App\Repository\CityRepositoryInterface;
use App\Settings\OrderSettings;
use LogicException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Event\PreSubmitEvent;
use Symfony\Component\Form\Extension\Core\Type\BirthdayType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Contracts\Translation\TranslatorInterface;

class OrderType extends AbstractType {

    public function __construct(
        private readonly OrderSettings $orderSettings,
        private readonly FareLevelSetter $fareLevelSetter,
        private readonly CityRepositoryInterface $cityRepository,
        private readonly TranslatorInterface $translator
    ) {

    }

    public function configureOptions(OptionsResolver $resolver): void {
        $resolver->setDefault('depositor_firstname_warning', null);
        $resolver->setDefault('exclude_student', null);
        $resolver->setDefault('validation_groups', function(FormInterface $form): array {
            $order = $form->getData();

            if(!$order instanceof Order) {
                throw new LogicException(sprintf('Bound object must be of type %s, %s given', Order::class, gettype($order)));
            }

            if($order->getIban() !== $order->getPreventEncryptionValue()) {
                return ['Default', 'iban'];
            }

            return ['Default'];
        });
    }

    /**
     * @return Student[]
     */
    private function getListedStudents(Order|null $order): array {
        $students = $order?->getSiblings()->map(fn(StudentSibling $sibling): Student|null => $sibling->getStudentAtSchool())->toArray() ?? [ ];

        return array_values(array_filter($students));
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void {
        $builder
            ->add('depositorFirstname', TextType::class, [
                'label' => 'label.firstname',
                'attr' => [
                    'data-warning-at-input' => $options['depositor_firstname_warning'],
                    'data-warning-for-input' => $this->translator->trans('orders.place.same_name_as_student_warning')
                ]
            ])
            ->add('depositorLastname', TextType::class, [
                'label' => 'label.lastname'
            ])
            ->add('depositorBirthday', BirthdayType::class, [
                'label' => 'label.birthday'
            ])
            ->add('depositorStreet', TextType::class, [
                'label' => 'label.street'
            ])
            ->add('depositorHouseNumber', TextType::class, [
                'label' => 'label.house_number'
            ])
            ->add('depositorPlz', IntegerType::class, [
                'label' => 'label.plz'
            ])
            ->add('depositorCity', TextType::class, [
                'label' => 'label.city'
            ])
            ->add('depositorCountry', CountryType::class)
            ->add('depositorPhoneNumber', PhoneNumberType::class, [
                'label' => 'label.phone',
            ])
            ->add('depositorEmail', EmailType::class, [
                'label' => 'label.email',
            ])
            ->add('iban', IbanType::class, [
                'label' => 'label.iban',
            ])
            ->add('siblings', CollectionType::class, [
                'entry_type' => StudentSiblingType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'entry_options' => [
                    'exclude_student' => $options['exclude_student'],
                    'listed_students' => $this->getListedStudents($builder->getData())
                ]
            ])
            ->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) {
                // See https://symfonycasts.com/screencast/collections/embedded-validation#fixing-collectiontype-validation-bug
                $data = $event->getData();

                if(array_key_exists('siblings', $data)) {
                    $data['siblings'] = array_values($data['siblings']);
                }

                $event->setData($data);
            });

        if(count($this->orderSettings->confirmations) > 0) {
            $builder
                ->add('confirm', CheckboxType::class, [
                    'label' => 'label.confirm_confirmations',
                    'mapped' => false,
                    'required' => true,
                    'constraints' => [
                        new IsTrue()
                    ]
                ]);
        }

        // Fix city name
        $builder
            ->addEventListener(FormEvents::PRE_SUBMIT, function(PreSubmitEvent $event) {
                $data = $event->getData();

                if(!isset($data['depositorPlz'])) {
                    return;
                }

                $plz = $data['depositorPlz'];

                if(empty($plz)) {
                    return;
                }

                $city = $this->cityRepository->findByPlz($plz);

                if($city === null) {
                    return;
                }

                $data['depositorCity'] = $city->getName();
                $event->setData($data);
            });

        $builder
            // Fare level must be set here so validation does not fail. Existing orders keep theirs, it changes with the city only (see OrderPlacedEventSubscriber)
            ->addEventListener(FormEvents::POST_SET_DATA, function (FormEvent $event) {
                $order = $event->getData();

                if(!$order instanceof Order) {
                    return;
                }

                if(empty($order->getCity())) {
                    return;
                }

                if($order->getId() === null) {
                    $this->fareLevelSetter->setFareLevel($order);
                }
            });
    }
}
