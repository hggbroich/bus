<?php

namespace App\Controller\Order;

use App\Api\Checksum;
use App\Doctrine\LockingTransaction;
use App\Entity\Order;
use App\Form\OrderType;
use App\Order\OrderFiller;
use App\Order\SiblingOrderUpdater;
use App\Repository\OrderRepositoryInterface;
use App\Security\Voter\OrderVoter;
use App\Settings\OrderSettings;
use Doctrine\DBAL\Exception\RetryableException;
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
        SiblingOrderUpdater $siblingOrderUpdater,
        Checksum $checksum,
        LockingTransaction $transaction
    ): Response {
        $this->denyAccessUnlessGranted(OrderVoter::EDIT, $order);

        if(!$request->isMethod('POST')) {
            return $this->editOrder($order, $request, $orderRepository, $orderFiller, $siblingOrderUpdater, $checksum);
        }

        try {
            // The order stays locked from comparing the checksum to saving, so no change slips in between
            return $transaction->run(function() use($order, $request, $orderRepository, $orderFiller, $siblingOrderUpdater, $checksum): Response {
                if($orderRepository->findOneByIdForUpdate($order->getId()) === null) {
                    throw $this->createNotFoundException();
                }

                return $this->editOrder($order, $request, $orderRepository, $orderFiller, $siblingOrderUpdater, $checksum);
            });
        } catch(RetryableException) {
            $this->addFlash('error', 'orders.edit.locked');

            return $this->redirectToRoute('edit_order', [
                'uuid' => $order->getUuid()
            ]);
        }
    }

    private function editOrder(Order $order, Request $request, OrderRepositoryInterface $orderRepository, OrderFiller $orderFiller, SiblingOrderUpdater $siblingOrderUpdater, Checksum $checksum): Response {
        $currentChecksum = $checksum->forOrder($order);

        // The form sends all fields back, so an outdated one would undo what the school changed in the meantime.
        if($request->isMethod('POST') && $request->request->getString('checksum') !== $currentChecksum) {
            $this->addFlash('error', 'orders.edit.outdated');

            return $this->redirectToRoute('edit_order', [
                'uuid' => $order->getUuid()
            ]);
        }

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
            'checksum' => $currentChecksum,
            'student' => $order->getStudent(),
            'confirmations' => $order->getConfirmations()
        ]);
    }
}
