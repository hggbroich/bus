<?php

namespace App\Controller\Admin;

use App\Controller\Admin\Field\DistanceField;
use App\Entity\Student;
use App\Form\DistanceType;
use App\Import\BusCompanyData\BusCompanyDataImporter;
use App\Import\BusCompanyData\ImportBusCompanyDataRequest;
use App\Import\BusCompanyData\ImportBusCompanyDataRequestType;
use App\Import\StudentData\ImportRequest as StudentDataImportRequest;
use App\Import\StudentData\ImportRequestType as StudentDataImportRequestType;
use App\Import\StudentData\StudentDataImporter;
use App\Import\Students\CsvSchildImporter;
use App\Import\Students\ImportRequest;
use App\Import\Students\ImportRequestType;
use App\Repository\SchoolRepositoryInterface;
use App\Settings\OrderSettings;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Exception;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Forms for orders search for students as well
#[IsGranted(new Expression('is_granted("ROLE_STUDENT_ADMIN") or (subject === "autocomplete" and is_granted("ROLE_ORDER_ADMIN"))'), subject: new Expression('request.attributes.get("crudAction")'))]
class StudentCrudController extends AbstractCrudController
{

    private const string OnlyNewOrdersHelp = 'Gilt für neue Bestellungen. Vorhandene Bestellungen bitte dort ändern.';

    private const string MissingInOrdersHelp = 'Eine Änderung gilt für neue Bestellungen. Fehlt die Angabe in Bestellungen des laufenden oder eines späteren Schuljahrs, ergänzt das Portal sie beim Speichern der Änderung auch dort. Andere Werte bitte in der Bestellung ändern.';

    public function __construct(private readonly AdminUrlGenerator $urlGenerator) {

    }

    public static function getEntityFqcn(): string {
        return Student::class;
    }

    public function configureAssets(Assets $assets): Assets {
        return parent::configureAssets($assets)
            ->addAssetMapperEntry('maps-button');
    }

    public function configureCrud(Crud $crud): Crud {
        return $crud
            ->setEntityLabelInSingular('Schüler(in)')
            ->setEntityLabelInPlural('Schüler')
            ->overrideTemplate('crud/detail', 'admin/pages/students/detail.html.twig')
            ->overrideTemplate('crud/edit', 'admin/pages/students/edit.html.twig')
            ->renderContentMaximized()
            ->setPaginatorPageSize(35);
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore {
        $student = $responseParameters->get('entity')?->getInstance() ?? null;

        if($student instanceof Student) {
            $responseParameters->set('publicSchoolIsNoPublicGymnasium', $student->getPublicSchool()?->isKnownToBeNoPublicGymnasium() === true);
        }

        return $responseParameters;
    }

    public function configureActions(Actions $actions): Actions {
        $importAction = Action::new('import', 'Importieren', 'fa-solid fa-upload')
            ->linkToCrudAction('import')
            ->createAsGlobalAction();

        $busCompanyImportAction = Action::new('importFromBusCompany', 'Von Busunternehmen importieren', 'fa-solid fa-upload')
            ->linkToCrudAction('importFromBusCompany')
            ->createAsGlobalAction();

        $studentDataImportAction = Action::new('importStudentData', 'Bestandsdaten importieren', 'fa-solid fa-upload')
            ->linkToCrudAction('importStudentData')
            ->createAsGlobalAction();

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $importAction)
            ->add(Crud::PAGE_INDEX, $busCompanyImportAction)
            ->add(Crud::PAGE_INDEX, $studentDataImportAction)
            ->disable(Action::NEW, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFilters(Filters $filters): Filters {
        return $filters
            ->add('status')
            ->add('firstname')
            ->add('lastname')
            ->add('externalId')
            ->add('grade')
            ->add('email')
            ->add('plz')
            ->add('city')
            ->add('sgb12')
            ->add('stop')
            ->add('publicSchool')
            ->add('distanceToPublicSchool')
            ->add('confirmedDistanceToPublicSchool')
            ->add('distanceToSchool')
            ->add('confirmedDistanceToSchool')
            ->add('busCompanyCustomerId');
    }

    public function configureFields(string $pageName): iterable {
        return [
            FormField::addTab('Stammdaten'),
            FormField::addColumn(6),
            TextField::new('externalId')
                ->setLabel('Schild-ID')
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('status')
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('firstname')
                ->setLabel('Vorname')
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('lastname')
                ->setLabel('Nachname')
                ->setDisabled(),
            FormField::addColumn(6),
            EmailField::new('email')
                ->setLabel('E-Mail')
                ->setRequired(false)
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('grade')
                ->setLabel('Klasse')
                ->setRequired(false)
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('street')
                ->setLabel('Straße')
                ->setRequired(false)
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('houseNumber')
                ->setLabel('Hausnummer')
                ->setRequired(false)
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            IntegerField::new('plz')
                ->setLabel('PLZ')
                ->setRequired(false)
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            TextField::new('city')
                ->setLabel('Stadt')
                ->setRequired(false)
                ->hideOnIndex()
                ->setDisabled(),
            FormField::addColumn(6),
            DateField::new('entranceDate')
                ->setLabel('Eintrittsdatum')
                ->setDisabled()
                ->hideOnIndex(),
            FormField::addColumn(6),
            DateField::new('leaveDate')
                ->setLabel('Abgangsdatum')
                ->setDisabled()
                ->hideOnIndex(),
            FormField::addColumn(6),
            DateField::new('birthday')
                ->setLabel('Geburtstag')
                ->setDisabled()
                ->hideOnIndex(),
            FormField::addColumn(6),
            ChoiceField::new('gender')
                ->setLabel('Geschlecht')
                ->setDisabled()
                ->hideOnIndex(),

            FormField::addTab('Bus- und Haltestellendaten'),
            FormField::addColumn(6),
            TextField::new('busCompanyCustomerId')
                ->setLabel('Kundennummer Busunternehmen')
                ->setHelp(self::MissingInOrdersHelp),
            FormField::addColumn(6),
            AssociationField::new('paymentInterval', 'Zahlungsintervall')
                ->setHelp(self::MissingInOrdersHelp),
            FormField::addColumn(6),
            BooleanField::new('sgb12')
                ->setLabel('SGB12')
                ->setRequired(false)
                ->setHelp('Gilt auch für vorhandene Bestellungen des laufenden und jedes späteren Schuljahrs. Ein neues Schuljahr beginnt am 1. August.')
                ->hideOnIndex(),
            FormField::addColumn(6),
            AssociationField::new('stop')
                ->setLabel('Haltestelle')
                ->setHelp(self::OnlyNewOrdersHelp)
                ->autocomplete()
                ->setRequired(false)
                ->hideOnIndex(),
            FormField::addColumn(6),
            FormField::addFieldset('Öffentliche Schule'),
            AssociationField::new('publicSchool')
                ->setLabel('Öffentliche Schule')
                ->setHelp(self::OnlyNewOrdersHelp)
                ->autocomplete()
                ->setRequired(false)
                ->hideOnIndex(),
            NumberField::new('distanceToPublicSchool')
                ->setFormType(DistanceType::class)
                ->setNumDecimals(1)
                ->setLabel('Distanz zur öffentlichen Schule (Eltern)')
                ->setRequired(false)
                ->setFormTypeOption('empty_data', '0')
                ->setHelp('in km')
                ->hideOnIndex(),
            BooleanField::new('isDistanceToPublicSchoolConfirmed', 'Distanz zur öff. Schule bestätigt')
                ->setDisabled(true)
                ->setVirtual(true)
                ->hideOnDetail()
                ->hideOnForm(),
            DistanceField::new('confirmedDistanceToPublicSchool')
                ->setLabel('Distanz zur öffentlichen Schule (geprüft)')
                ->setRequired(false)
                ->setFormTypeOption('empty_data', '0')
                ->setHelp('in km. ' . self::OnlyNewOrdersHelp)
                ->setFormTypeOption('school_field_id', 'Student_publicSchool_autocomplete')
                ->hideOnIndex(),
            FormField::addColumn(6),
            FormField::addFieldset('Eigene Schule'),
            NumberField::new('distanceToSchool')
                ->setFormType(DistanceType::class)
                ->setNumDecimals(1)
                ->setLabel('Distanz zur Schule (Eltern)')
                ->setRequired(false)
                ->setFormTypeOption('empty_data', '0')
                ->setHelp('in km')
                ->hideOnIndex(),
            BooleanField::new('isDistanceToSchoolConfirmed', 'Distanz zur Schule bestätigt')
                ->setDisabled(true)
                ->setVirtual(true)
                ->hideOnDetail()
                ->hideOnForm(),
            DistanceField::new('confirmedDistanceToSchool')
                ->setLabel('Distanz zur Schule (geprüft)')
                ->setRequired(false)
                ->setFormTypeOption('empty_data', '0')
                ->setHelp('in km. ' . self::OnlyNewOrdersHelp)
                ->hideOnIndex(),
        ];
    }

    #[AdminRoute('/import', name: 'import_students')]
    public function import(CsvSchildImporter $importer, Request $request): Response {
        $importRequest = new ImportRequest();
        $form = $this->createForm(ImportRequestType::class, $importRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $result = $importer->import($importRequest);
                $this->addFlash('success', sprintf('%d Schüler neu importiert, %d Schüler aktualisiert und %d Schüler gelöscht.', $result->added, $result->updated, $result->removed));

                if(count($result->kept) > 0) {
                    // The admin area shows messages as HTML.
                    $names = htmlspecialchars(implode('; ', $result->kept));
                    $this->addFlash('warning', sprintf('%d Schüler fehlen in der CSV-Datei, wurden aber nicht gelöscht, da sie in Bestellungen vorkommen. Sie haben jetzt den Status „Abgänger“: %s', count($result->kept), $names));
                }

                $url = $this->urlGenerator->setController(StudentCrudController::class)->setAction(Action::INDEX)->generateUrl();
                return $this->redirect($url);
            } catch (Exception $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'action' => 'Importieren',
            'header' => 'Schüler und Schülerinnen importieren'
        ]);
    }

    #[AdminRoute('/import/buscompany', name: 'import_buscompany')]
    public function importFromBusCompany(BusCompanyDataImporter $importer, Request $request): Response {
        $importRequest = new ImportBusCompanyDataRequest();
        $form = $this->createForm(ImportBusCompanyDataRequestType::class, $importRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $updatedStudentsCount = $importer->import($importRequest);
                $this->addFlash('success', sprintf('Daten zu %d Schülern importiert und aktualisiert.', $updatedStudentsCount));

                $url = $this->urlGenerator->setController(StudentCrudController::class)->setAction(Action::INDEX)->generateUrl();
                return $this->redirect($url);
            } catch (Exception $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'action' => 'Importieren',
            'header' => 'Daten von Busunternehmen importieren'
        ]);
    }

    #[AdminRoute('/import/studentdata', name: 'import_studentdata')]
    public function importStudentData(StudentDataImporter $importer, Request $request): Response {
        $importRequest = new StudentDataImportRequest();
        $form = $this->createForm(StudentDataImportRequestType::class, $importRequest);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            try {
                $updatedStudentsCount = $importer->import($importRequest);
                $this->addFlash('success', sprintf('Daten zu %d Schülern importiert und aktualisiert.', $updatedStudentsCount));

                $url = $this->urlGenerator->setController(StudentCrudController::class)->setAction(Action::INDEX)->generateUrl();
                return $this->redirect($url);
            } catch (Exception $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/form.html.twig', [
            'form' => $form->createView(),
            'action' => 'Importieren',
            'header' => 'Daten von Schülern importieren'
        ]);
    }

    #[AdminRoute('/{id}/maps', name: 'redirect_maps')]
    public function redirectToMaps(
        #[MapEntity] Student $student,
        #[MapQueryParameter] int|null $schoolId,
        SchoolRepositoryInterface $schoolRepository,
        OrderSettings $orderSettings
    ): RedirectResponse {
        $url = "https://www.google.com/maps/dir/?api=1&travelmode=walking&origin={street} {houseNumber}, {plz} {city}&destination={destAddress}, {destPLZ} {destCity}";
        $url = str_replace('{street}', $student->getStreet(), $url);
        $url = str_replace('{houseNumber}', $student->getHouseNumber(), $url);
        $url = str_replace('{plz}', $student->getPlz(), $url);
        $url = str_replace('{city}', $student->getCity(), $url);

        if($schoolId === null) {
            $school = $orderSettings->school;
        } else {
            $school = $schoolRepository->findById($schoolId);
        }

        if($school === null) {
            throw new NotFoundHttpException();
        }

        $url = str_replace('{destAddress}', $school->getAddress(), $url);
        $url = str_replace('{destPLZ}', $school->getPlz(), $url);
        $url = str_replace('{destCity}', $school->getCity(), $url);

        return $this->redirect($url);
    }
}
