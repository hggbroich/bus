<?php

namespace App\Controller\Order;

use App\Entity\Order;
use App\Order\SiblingOrderUpdater;
use App\Repository\OrderRepositoryInterface;
use App\Security\Voter\OrderVoter;
use SchulIT\CommonBundle\Form\ConfirmType;
use SchulIT\CommonBundle\Http\Attribute\ForbiddenRedirect;
use SchulIT\CommonBundle\Http\Attribute\NotFoundRedirect;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RemoveOrderAction extends AbstractController {

    use ChangedSiblingOrdersTrait;

    #[NotFoundRedirect(redirectRoute: 'orders', flashMessage: 'orders.not_found')]
    #[ForbiddenRedirect(redirectRoute: 'orders', flashMessage: 'orders.not_found')]
    #[Route('/orders/{uuid}/remove', name: 'remove_order')]
    public function __invoke(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Order $order,
        Request $request,
        OrderRepositoryInterface $orderRepository,
        SiblingOrderUpdater $siblingOrderUpdater
    ): Response {
        $this->denyAccessUnlessGranted(OrderVoter::REMOVE, $order);

        $form = $this->createForm(ConfirmType::class, null, [
            'message' => 'orders.remove.confirm',
            'message_parameters' => [
                '%firstname%' => $order->getStudent()->getFirstname(),
                '%lastname%' => $order->getStudent()->getLastname(),
                '%grade%' => $order->getStudent()->getGrade()
            ]
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $changedOrders = $siblingOrderUpdater->removeFromOrdersOfSiblings($order);
            $orderRepository->remove($order);
            $this->addFlash('success', 'orders.remove.success');
            $this->addFlashForChangedSiblingOrders($changedOrders);

            return $this->redirectToRoute('orders');
        }

        return $this->render('orders/remove.html.twig', [
            'form' => $form->createView(),
            'order' => $order
        ]);
    }
}
