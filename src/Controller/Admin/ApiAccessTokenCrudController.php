<?php

namespace App\Controller\Admin;

use App\Entity\ApiAccessToken;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class ApiAccessTokenCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string {
        return ApiAccessToken::class;
    }

    public function configureCrud(Crud $crud): Crud {
        return $crud
            ->setEntityLabelInSingular('API-Token')
            ->setEntityLabelInPlural('API-Tokens');
    }

    public function configureActions(Actions $actions): Actions {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable {
        return [
            AssociationField::new('user', 'Benutzer'),
            TextField::new('description', 'Beschreibung'),
            BooleanField::new('canWrite', 'Darf schreiben')
                ->renderAsSwitch(false),
            BooleanField::new('canCreateAndDelete', 'Darf anlegen und löschen')
                ->setHelp('Gilt nur zusammen mit „Darf schreiben“.')
                ->renderAsSwitch(false),
            BooleanField::new('canChangeSettings', 'Darf Einstellungen ändern')
                ->setHelp('Bestellschuljahr, Zeiträume, Stichtag und Mindestentfernungen. Gilt nur zusammen mit „Darf schreiben“.')
                ->renderAsSwitch(false)
        ];
    }
}
