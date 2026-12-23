<?php

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Entity\Student;
use App\Entity\Ticket;
use App\Export\Order\Exporter;
use App\Export\Order\ExportRequest;
use App\Export\Order\ExportRequestType;
use App\Export\OrderSiblings\Exporter as SiblingExporter;
use App\Export\OrderSiblings\ExportRequest as SiblingExportRequest;
use App\Export\OrderSiblings\ExportRequestType as SiblingExportRequestType;
use App\Export\OrderBezReg\Exporter as BezRegExporter;
use App\Export\OrderBezReg\ExportRequest as BezRegExportRequest;
use App\Export\OrderBezReg\ExportRequestType as BezRegExportRequestType;
use App\FareLevel\FareLevelSetter;
use App\Form\ChooseStudentForOrderType;
use App\Form\DistanceType;
use App\Form\Type\IbanType;
use App\Order\Check\OrderChecker;
use App\Order\Continuation\ContinuationOverview;
use App\Order\Continuation\ContinuationQueue;
use App\Order\Continuation\ContinueOrderManager;
use App\Order\Continuation\ContinueOrdersRequest;
use App\Order\Continuation\ContinueOrdersType;
use App\Order\CurrentSchoolYear;
use App\Order\MissingSiblingFinder;
use App\Order\OrderFiller;
use App\Order\OrderWindow;
use App\Order\SiblingOrderUpdater;
use App\Order\StudentDifferenceFinder;
use App\Repository\OrderRepositoryInterface;
use App\Repository\StudentRepositoryInterface;
use App\Settings\OrderSettings;
use App\UI\SchoolYearFormatter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Override;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_ORDER_ADMIN')]
class OrderCrudController extends AbstractCrudController
{

    private const string OnlyThisOrderHelp = 'Gilt nur für diese Bestellung. Für künftige Bestellungen bitte auch beim Schüler ändern.';

    public function __construct(
        private readonly AdminUrlGenerator $urlGenerator,
        private readonly OrderChecker $orderChecker,
        private readonly RequestStack $requestStack,
        private readonly OrderFiller $orderFiller,
        private readonly FareLevelSetter $fareLevelSetter,
        private readonly StudentRepositoryInterface $studentRepository,
        private readonly OrderSettings $orderSettings,
        private readonly SchoolYearFormatter $schoolYearFormatter,
        private readonly TranslatorInterface $translator,
        private readonly SiblingOrderUpdater $siblingOrderUpdater,
        private readonly MissingSiblingFinder $missingSiblingFinder,
        private readonly StudentDifferenceFinder $studentDifferenceFinder
    ) {

    }

    public static function getEntityFqcn(): string {
        return Order::class;
    }

    public function configureCrud(Crud $crud): Crud {
        return $crud
            ->setEntityLabelInSingular('Bestellung')
            ->setEntityLabelInPlural('Bestellungen')
            ->overrideTemplate('crud/detail', 'admin/pages/orders/detail.html.twig')
            ->overrideTemplate('crud/edit', 'admin/pages/orders/edit.html.twig')
            ->renderContentMaximized()
            ->setPaginatorPageSize(35)
            ->setFormOptions([
                'validation_groups' => fn(FormInterface $form): array => $this->getValidationGroups($form->getData())
            ]);
    }

    /**
     * Background processes record their own name, which has no translation if it is new.
     */
    private function translateOrigin(string $origin): string {
        $key = sprintf('audit.origins.%s', $origin);
        $translation = $this->translator->trans($key);

        return $translation !== $key ? $translation : $origin;
    }

    /**
     * The form shows the preview of the IBAN, which is no valid IBAN. Only a changed IBAN is validated, as in OrderType.
     */
    private function getValidationGroups(mixed $order): array {
        if($order instanceof Order && $order->getIban() !== $order->getPreventEncryptionValue()) {
            return [ 'Default', 'iban' ];
        }

        return [ 'Default' ];
    }

    /**
     * The export needs a ticket. The portal calculates one only for a new order of the school year parents order for, or
     * when data the ticket depends on changes. The submitted school year counts, as it may change in the same form.
     */
    private function validateChosenTicket(Ticket|null $ticket, ExecutionContextInterface $context): void {
        $order = $context->getRoot()->getData();

        if($ticket !== null || !$order instanceof Order) {
            return;
        }

        if($order->getId() !== null || $order->getSchoolYear() !== $this->orderSettings->schoolYear) {
            $context->addViolation('Bitte ein Ticket auswählen.');
        }
    }

    public function configureFilters(Filters $filters): Filters {
        return $filters
            ->add('student')
            ->add('schoolYear')
            ->add('ticket')
            ->add('createdAt')
            ->add('isIncorrect');
    }

    public function configureActions(Actions $actions): Actions {
        $exportAction = Action::new('export', 'Exportieren', 'fa-solid fa-download')
            ->linkToCrudAction('export')
            ->createAsGlobalAction();

        $exportSiblingsAction = Action::new('exportSiblings', 'Geschwisterkinder exportieren', 'fa-solid fa-download')
            ->linkToCrudAction('exportSiblings')
            ->createAsGlobalAction();

        $exportBezRegAction = Action::new('exportBezReg', 'Export für BR', 'fa-solid fa-download')
            ->linkToCrudAction('exportBezReg')
            ->createAsGlobalAction();

        $checkAction = Action::new('check', 'Bestellungen prüfen', 'fa-solid fa-clipboard-check')
            ->linkToCrudAction('checkOrders')
            ->createAsGlobalAction();

        $showInvalidAction = Action::new('incorrect', 'Ungültige Bestellungen anzeigen', 'fas fa-exclamation-triangle')
            ->linkToCrudAction('showIncorrect')
            ->createAsGlobalAction();

        $showDifferencesAction = Action::new('differences', 'Abweichungen vom Schüler anzeigen', 'fas fa-not-equal')
            ->linkToCrudAction('showDifferences')
            ->createAsGlobalAction();

        $continueAction = Action::new('continue', 'Bestellungen fortschreiben')
            ->linkToCrudAction('continueOrders')
            ->createAsGlobalAction();

        $showContinuationAction = Action::new('continuation', 'Stand der Fortschreibung anzeigen')
            ->linkToCrudAction('showContinuation')
            ->createAsGlobalAction();

        $createAction = Action::new('create', 'Erstellen')
            ->linkToCrudAction('createOrder')
            ->asPrimaryAction()
            ->createAsGlobalAction();

        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createAction)
            ->add(Crud::PAGE_INDEX, $exportAction)
            ->add(Crud::PAGE_INDEX, $exportSiblingsAction)
            ->add(Crud::PAGE_INDEX, $exportBezRegAction)
            ->add(Crud::PAGE_INDEX, $checkAction)
            ->add(Crud::PAGE_INDEX, $showInvalidAction)
            ->add(Crud::PAGE_INDEX, $showDifferencesAction)
            ->add(Crud::PAGE_INDEX, $continueAction)
            ->add(Crud::PAGE_INDEX, $showContinuationAction)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->remove(Crud::PAGE_INDEX, Action::NEW)
            ->remove(Crud::PAGE_NEW, Action::SAVE_AND_ADD_ANOTHER);
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore {
        $order = $responseParameters->get('entity')?->getInstance() ?? null;

        if(!$order instanceof Order || $order->getId() === null) {
            return $responseParameters;
        }

        $violations = $this->orderChecker->check($order);
        $responseParameters->set('violations', $violations);
        $responseParameters->set('isCheckResultKept', $order->isIncorrect() && !$this->orderChecker->isInCheckWindow($order));
        $responseParameters->set('differences', $this->studentDifferenceFinder->find($order));

        return $responseParameters;
    }

    public function configureFields(string $pageName): iterable {
        // The portal calculates ticket and fare level only with the settings of the school year parents order for. A new
        // order may be entered for another school year, so the fare level stays selectable until the order is saved.
        $order = $this->getContext()?->getEntity()?->getInstance();
        $isCalculated = $pageName !== Crud::PAGE_NEW && $order instanceof Order && $order->getSchoolYear() === $this->orderSettings->schoolYear;
        $calculationHelp = fn(string $value): string => match(true) {
            $isCalculated => '',
            $pageName === Crud::PAGE_NEW => sprintf('Im Bestellschuljahr berechnet das Portal %s. Für andere Schuljahre bitte selbst auswählen.', $value),
            default => sprintf('Das Portal berechnet %s nur für Bestellungen im Bestellschuljahr. Für dieses Schuljahr bitte selbst auswählen.', $value)
        };

        return [
            FormField::addTab('Schülerdaten'),
            FormField::addColumn(6),
            AssociationField::new('student', 'Schüler/Schülerin')
                ->setDisabled(),

            FormField::addColumn(6),
            IntegerField::new('schoolYear', 'Schuljahr')
                ->setHelp('Anzugeben ist das erste Jahr, also 2026 für das Schuljahr 2026/27.')
                ->formatValue(fn(int|null $schoolYear): string|null => $schoolYear === null ? null : $this->schoolYearFormatter->format($schoolYear)),

            FormField::addColumn(6),
            BooleanField::new('excludedFromContinuation', 'Nicht fortschreiben')
                ->setHelp('Für das folgende Schuljahr entsteht aus dieser Bestellung keine neue.')
                ->renderAsSwitch(false)
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('firstname', 'Vorname'),

            FormField::addColumn(6),
            TextField::new('lastname', 'Nachname'),

            FormField::addColumn(6),
            DateField::new('birthday', 'Geburtstag')
                ->hideOnIndex(),

            FormField::addColumn(6),
            ChoiceField::new('gender', 'Geschlecht')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('street', 'Strasse')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('houseNumber', 'Hausnummer')
                ->setRequired(false)
                ->setFormTypeOption('empty_data', '')
                ->hideOnIndex(),

            FormField::addColumn(6),
            IntegerField::new('plz', 'PLZ')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('city', 'Ort')
                ->hideOnIndex(),

            FormField::addTab('Informationen zum Ticket'),

            FormField::addColumn(6),
            AssociationField::new('ticket', 'Ticket')
                ->setHelp($calculationHelp('das Ticket'))
                ->setFormTypeOption('constraints', [ new Callback($this->validateChosenTicket(...)) ]),

            FormField::addColumn(6),
            TextField::new('busCompanyCustomerId', 'Kundennummer Busunternehmen')
                ->setHelp(self::OnlyThisOrderHelp),

            FormField::addColumn(6),
            AssociationField::new('stop', 'Haltestelle')
                ->setHelp(self::OnlyThisOrderHelp)
                ->hideOnIndex(),

            FormField::addColumn(6),
            AssociationField::new('publicSchool', 'Öffentliche Schule')
                ->setHelp(self::OnlyThisOrderHelp)
                ->autocomplete()
                ->setRequired(false)
                ->hideOnIndex(),

            FormField::addColumn(6),
            NumberField::new('confirmedDistanceToSchool', 'Distanz zur Schule (geprüft)')
                ->setFormType(DistanceType::class)
                ->setNumDecimals(1)
                ->setHelp('in km. ' . self::OnlyThisOrderHelp)
                ->hideOnIndex(),

            FormField::addColumn(6),
            NumberField::new('confirmedDistanceToPublicSchool', 'Distanz zur öffentlichen Schule (geprüft)')
                ->setFormType(DistanceType::class)
                ->setNumDecimals(1)
                ->setHelp('in km. ' . self::OnlyThisOrderHelp)
                ->hideOnIndex(),

            FormField::addColumn(6),
            AssociationField::new('fareLevel', 'Preisstufe')
                ->setDisabled($isCalculated)
                ->setHelp($isCalculated
                    ? 'Die Preisstufe wird automatisch anhand des Wohnortes des Kindes ermittelt und automatisch gesetzt. Bereits vorab ausgewählte Werte werden überschrieben.'
                    : $calculationHelp('die Preisstufe'))
                ->hideOnIndex(),

            FormField::addColumn(6),
            AssociationField::new('paymentInterval', 'Zahlungsintervall')
                ->setHelp(self::OnlyThisOrderHelp)
                ->hideOnIndex(),

            FormField::addColumn(6),
            BooleanField::new('sgb12', 'SGB12')
                ->setHelp('Bitte beim Schüler ändern. Das Portal übernimmt es in dessen Bestellungen für das laufende und das kommende Schuljahr.')
                ->setDisabled()
                ->hideOnIndex(),

            FormField::addTab('Kontodaten'),

            FormField::addColumn(6),
            TextField::new('depositorFirstname', 'Vorname')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('depositorLastname', 'Nachname')
                ->hideOnIndex(),

            FormField::addColumn(6),
            DateField::new('depositorBirthday', 'Geburtstag')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('depositorStreet', 'Straße')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('depositorHouseNumber', 'Hausnummer')
                ->hideOnIndex(),

            FormField::addColumn(6),
            IntegerField::new('depositorPlz', 'PLZ')
                ->hideOnIndex(),

            TextField::new('depositorCity', 'Ort')
                ->hideOnIndex(),

            FormField::addColumn(6),
            AssociationField::new('depositorCountry', 'Land')
                ->hideOnIndex(),

            FormField::addColumn(6),
            TextField::new('depositorPhoneNumber', 'Telefonnummer')
                ->hideOnIndex(),
            FormField::addColumn(6),
            EmailField::new('depositorEmail', 'E-Mail-Adresse')
                ->hideOnIndex(),
            FormField::addColumn(6),
            TextField::new('iban', 'IBAN')
                ->setFormType(IbanType::class)
                ->setHelp('Die IBAN nach dem Abschicken des Formulars verschlüsselt und liegt online nicht mehr im Klartext vor. Wenn die IBAN hier nicht geändert wird, bleibt der verschlüsselte Wert erhalten.')
                ->hideOnIndex(),
            FormField::addColumn(6),

            FormField::addTab('Geschwister'),
            CollectionField::new('siblings', 'Geschwister')
                ->hideOnIndex()
                ->allowAdd()
                ->allowDelete()
                ->setEntryIsComplex()
                ->useEntryCrudForm()
                ->renderExpanded()
                ->setFormTypeOption('by_reference', false),

            FormField::addTab('Weitere Details')
                ->hideOnForm(),

            FormField::addColumn(6),
            TextField::new('createdBy', 'Erstellt von')
                ->setDisabled()
                ->hideWhenCreating()
                ->hideOnForm(),

            FormField::addColumn(6),
            TextField::new('createdVia', 'Erstellt über')
                ->formatValue(fn(string|null $via): string|null => $via === null ? null : $this->translateOrigin($via))
                ->setDisabled()
                ->hideOnIndex()
                ->hideWhenCreating()
                ->hideOnForm(),

            FormField::addColumn(6),
            DateTimeField::new('createdAt', 'Erstellt am')
                ->setDisabled()
                ->hideWhenCreating()
                ->hideOnForm(),

            FormField::addColumn(6),
            TextField::new('updatedBy', 'Aktualisiert von')
                ->setDisabled()
                ->hideWhenCreating()
                ->hideOnForm(),

            FormField::addColumn(6),
            DateTimeField::new('updatedAt', 'Aktualisiert am')
                ->setDisabled()
                ->hideWhenCreating()
                ->hideOnForm(),

            FormField::addColumn(6),
            DateTimeField::new('accountChangedAt', 'Konto zuletzt geändert am')
                ->setDisabled()
                ->hideOnForm(),

            FormField::addColumn(6),
            TextField::new('accountChangedVia', 'Konto zuletzt geändert über')
                ->formatValue(fn(string|null $via): string|null => $via === null ? null : $this->translateOrigin($via))
                ->setDisabled()
                ->hideOnForm(),

            FormField::addColumn(6),
            TextField::new('accountChangedBy', 'Konto zuletzt geändert von')
                ->setDisabled()
                ->hideOnForm(),

            FormField::addColumn(6),
            BooleanField::new('isIncorrect', 'Fehlerhafte Bestellung')
                ->setDisabled()
                ->hideOnForm(),
            DateTimeField::new('lastCheckedAt', 'Letzte Prüfung')
                ->setDisabled()
                ->hideOnForm(),

            FormField::addColumn(6),
            DateTimeField::new('continuedAt', 'Fortschreibung erledigt am')
                ->setDisabled()
                ->hideOnForm(),
        ];
    }

    #[AdminRoute('/export')]
    public function export(Exporter $exporter, Request $request): BinaryFileResponse|Response {
        $exportRequest = $exporter->createDefaultRequest();
        $form = $this->createForm(ExportRequestType::class, $exportRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            return $exporter->export($exportRequest);
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'header' => 'Bestellungen exportieren',
            'action' => 'Exportieren'
        ]);
    }

    #[AdminRoute('/export/siblings')]
    public function exportSiblings(SiblingExporter $exporter, Request $request): BinaryFileResponse|Response {
        $exportRequest = new SiblingExportRequest();
        $form = $this->createForm(SiblingExportRequestType::class, $exportRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            return $exporter->export($exportRequest);
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'header' => 'Geschwisterkinder exportieren',
            'action' => 'Exportieren'
        ]);
    }

    #[AdminRoute('/export/bezreg')]
    public function exportBezReg(BezRegExporter $exporter, Request $request): BinaryFileResponse|Response {
        $exportRequest = new BezRegExportRequest();
        $exportRequest->schoolYear = $this->orderSettings->schoolYear;
        $form = $this->createForm(BezRegExportRequestType::class, $exportRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            return $exporter->export($exportRequest);
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'header' => 'Export für BR',
            'action' => 'Exportieren'
        ]);
    }

    #[AdminRoute('/check')]
    public function checkOrders(OrderChecker $orderChecker): RedirectResponse {
        $count = $orderChecker->checkAllInCurrentWindowAsync();

        $this->addFlash('success', sprintf('%d Bestellung(en) wurden zur Prüfung eingereiht. Die Bestellungen werden asynchron geprüft.', $count));

        $url = $this->urlGenerator->setController(OrderCrudController::class)->setAction(Action::INDEX)->generateUrl();
        return $this->redirect($url);
    }

    #[AdminRoute('/incorrect')]
    public function showIncorrect(): RedirectResponse {
        $url = $this->urlGenerator
            ->setController(OrderCrudController::class)
            ->setAction(Action::INDEX)
            ->set('filters[isIncorrect]', '1')
            ->generateUrl();
        return $this->redirect($url);
    }

    #[AdminRoute('/differences')]
    public function showDifferences(OrderRepositoryInterface $orderRepository, CurrentSchoolYear $currentSchoolYear): Response {
        $rows = [ ];

        foreach($orderRepository->findAllFromSchoolYear($currentSchoolYear->get()) as $order) {
            $differences = $this->studentDifferenceFinder->find($order);

            if(count($differences) > 0) {
                $rows[] = [ 'order' => $order, 'differences' => $differences ];
            }
        }

        return $this->render('admin/pages/orders/differences.html.twig', [
            'rows' => $rows,
            'header' => 'Abweichungen vom Schüler'
        ]);
    }

    #[AdminRoute('/create')]
    public function createOrder(Request $request): Response|RedirectResponse {
        $form = $this->createForm(ChooseStudentForOrderType::class);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $student = $form->get('student')->getData();

            if($student instanceof Student) {
                $url = $this->urlGenerator
                    ->setController(OrderCrudController::class)
                    ->setAction(Action::NEW)
                    ->set('student', $student->getUuid())
                    ->generateUrl();
                return $this->redirect($url);
            }
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'header' => 'Schüler oder Schülerin auswählen',
            'action' => 'Weiter'
        ]);
    }

    #[AdminRoute('/continue')]
    public function continueOrders(Request $request, ContinueOrderManager $continueOrderManager): Response {
        $continueRequest = new ContinueOrdersRequest();
        $continueRequest->schoolYear = $this->orderSettings->schoolYear;
        $continueRequest->shownSchoolYear = $this->orderSettings->schoolYear;
        $form = $this->createForm(ContinueOrdersType::class, $continueRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $count = $continueOrderManager->continueOrders($continueRequest);
            $this->addFlash('success', sprintf('Bei %d Bestellungen wird nun im Hintergrund geprüft, ob eine Fortschreibung möglich ist. Falls ja, wird eine Fortschreibung im System hinterlegt. Dieser Prozess läuft asynchron.', $count));

            $url = $this->urlGenerator->setController(OrderCrudController::class)->setAction(Action::INDEX)->generateUrl();
            return $this->redirect($url);
        }

        return $this->render('admin/pages/orders/continue.html.twig', [
            'form' => $form->createView(),
            'schoolYear' => $continueRequest->schoolYear,
            'header' => 'Bestellungen fortführen',
            'action' => 'Weiter'
        ]);
    }

    #[AdminRoute('/continuation')]
    public function showContinuation(
        ContinuationOverview $overview,
        ContinuationQueue $queue,
        OrderWindow $orderWindow,
        #[MapQueryParameter] string $excludeGrades = ''
    ): Response {
        $schoolYear = $this->orderSettings->schoolYear;
        $grades = array_values(array_filter(array_map(trim(...), explode(',', $excludeGrades)), fn(string $grade): bool => $grade !== ''));

        return $this->render('admin/pages/orders/continuation.html.twig', [
            'schoolYear' => $schoolYear,
            'isWindowOpen' => $orderWindow->isOpen(),
            'waiting' => $schoolYear === null ? 0 : $queue->countWaiting($schoolYear),
            'failed' => $schoolYear === null ? 0 : $queue->countFailed($schoolYear),
            'rows' => $schoolYear === null ? [ ] : $overview->create($schoolYear, $grades),
            'excludeGrades' => implode(', ', $grades),
            'header' => 'Stand der Fortschreibung'
        ]);
    }

    #[Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void {
        parent::persistEntity($entityManager, $entityInstance);
        $this->addFlashForMissingSiblings($entityInstance);
    }

    #[Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void {
        parent::updateEntity($entityManager, $entityInstance);
        $this->addFlashForMissingSiblings($entityInstance);
    }

    /**
     * The other order may belong to the parents, who would not notice a change. So the school office decides.
     */
    private function addFlashForMissingSiblings(Order $order): void {
        foreach($this->missingSiblingFinder->find($order) as $missingSibling) {
            $url = $this->urlGenerator->unsetAll()->setController(OrderCrudController::class)->setAction(Action::EDIT)->setEntityId($missingSibling->order->getId())->generateUrl();
            $student = $missingSibling->order->getStudent();

            // The admin area shows messages as HTML.
            $this->addFlash('warning', sprintf(
                'In der <a href="%s">Bestellung von %s</a> fehlt %s als Geschwisterkind. Bitte dort ergänzen, falls beide Geschwister sind, da das Ticket davon abhängt.',
                htmlspecialchars($url),
                htmlspecialchars(sprintf('%s %s', $student->getFirstname(), $student->getLastname())),
                htmlspecialchars(sprintf('%s %s', $missingSibling->student->getFirstname(), $missingSibling->student->getLastname()))
            ));
        }
    }

    /**
     * The school office deletes an order for the parents, so the siblings are unlinked as on the pages of the parents.
     * Parents delete orders of the school year they order for only. The school chooses the tickets of other school years,
     * so their orders stay as they are.
     */
    #[Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void {
        if($entityInstance->getSchoolYear() === $this->orderSettings->schoolYear) {
            $this->siblingOrderUpdater->removeFromOrdersOfSiblings($entityInstance);
        }

        parent::deleteEntity($entityManager, $entityInstance);
    }

    public function createEntity(string $entityFqcn): object {
        $entity = parent::createEntity($entityFqcn);
        $entity->setSchoolYear($this->orderSettings->schoolYear);

        $request = $this->requestStack->getMainRequest();
        $studentId = $request->query->get('student');

        if(empty($studentId)) {
            return $entity;
        }

        $student = $this->studentRepository->findOneByUuid($studentId);

        if($student === null) {
            return $entity;
        }

        $entity->setStudent($student);
        $this->orderFiller->copyProfileToOrder($entity, $student);
        $this->fareLevelSetter->setFareLevel($entity);

        return $entity;
    }
}
