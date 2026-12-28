<?php

declare(strict_types=1);

namespace App\Controller\Admin\Settings;

use App\Order\Continuation\ContinuationSettingsLock;
use App\Settings\OrderSettings;
use App\Ticket\TicketManager;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Jbtronics\SettingsBundle\Form\SettingsFormFactoryInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class OrderSettingsActionController extends AbstractController {

    public function __construct(private readonly SettingsManagerInterface $settingsManager,
                                private readonly SettingsFormFactoryInterface $formFactory,
                                private readonly AdminUrlGenerator $adminUrlGenerator,
                                private readonly TicketManager $ticketManager,
                                private readonly ContinuationSettingsLock $continuationSettingsLock) {

    }


    #[AdminRoute('/settings/orders', name: 'order_settings')]
    public function __invoke(Request $request): Response {
        $settings = $this->settingsManager->createTemporaryCopy(OrderSettings::class);
        $builder = $this->formFactory->createSettingsFormBuilder($settings);
        $form = $builder->getForm();

        $form->handleRequest($request);
        $isValid = $form->isSubmitted() && $form->isValid();

        if($isValid && $this->continuationSettingsLock->forbids($this->settingsManager->get(OrderSettings::class), $settings)) {
            $this->addFlash('danger', 'settings.orders.continuation_running');
        } else if($isValid) {
            $this->settingsManager->mergeTemporaryCopy($settings);
            $this->settingsManager->save($settings);

            $this->addFlash('success', 'settings.success');
            return $this->redirect(
                $this->adminUrlGenerator->setRoute('admin_order_settings')->generateUrl()
            );
        }

        return $this->render('admin/settings/order_settings.html.twig', [
            'form' => $form->createView(),
            'header' => 'settings.orders.label',
            'action' => 'actions.save',
            'assignment_strategies' => $this->ticketManager->getStrategies()
        ]);
    }
}
