<?php

namespace App\Controller\Order;

use App\Entity\Order;
use App\Form\OrderType;
use App\Order\OrderFiller;
use App\Order\SiblingOrderUpdater;
use App\Repository\OrderRepositoryInterface;
use App\Security\Voter\OrderVoter;
use App\Settings\OrderSettings;
use SchulIT\CommonBundle\Http\Attribute\ForbiddenRedirect;
use SchulIT\CommonBundle\Http\Attribute\NotFoundRedirect;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class EditOrderAction extends AbstractController {

    use ChangedSiblingOrdersTrait;

    #[NotFoundRedirect(redirectRoute: 'orders', flashMessage: 'orders.not_found')]
    #[ForbiddenRedirect(redirectRoute: 'orders', flashMessage: 'orders.not_found')]
    #[Route('/orders/{uuid}/edit', name: 'edit_order')]
    public function __invoke(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Order $order,
        Request $request,
        OrderRepositoryInterface $orderRepository,
        OrderSettings $orderSettings,
        OrderFiller $orderFiller,
        SiblingOrderUpdater $siblingOrderUpdater
    ): Response {
        $this->denyAccessUnlessGranted(OrderVoter::EDIT, $order);

        // The order keeps the data of the child it was placed with, which the school may have corrected in the order
        // itself. Changes of the profile reach the next order.
        $orderFiller->copyConfirmations($order);

        $previousSiblings = $siblingOrderUpdater->getSiblingsAtSchool($order);

        $form = $this->createForm(OrderType::class, $order, [
            'exclude_student' => $order->getStudent(),
            'depositor_firstname_warning' => $order->getStudent()->getFirstname()
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $changedOrders = $siblingOrderUpdater->updateOrdersOfSiblings($order, $order->getCreatedBy(), $previousSiblings);
            $orderRepository->persist($order);
            $this->addFlash('success', 'orders.edit.success');
            $this->addFlashForChangedSiblingOrders($changedOrders);

            return $this->redirectToRoute('show_order', [
                'uuid' => $order->getUuid()
            ]);
        }

        return $this->render('orders/edit.html.twig', [
            'form' => $form->createView(),
            'order' => $order,
            'student' => $order->getStudent(),
            'confirmations' => $order->getConfirmations()
        ]);
    }
}
