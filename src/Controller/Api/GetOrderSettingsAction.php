<?php

namespace App\Controller\Api;

use App\Api\OrderSettingsView;
use App\Settings\OrderSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetOrderSettingsAction extends AbstractController {

    /**
     * The school calculates tickets and claims itself, so it needs the rules of the portal. They belong to the school year
     * named, as the portal keeps one set of settings only.
     */
    #[Route('/api/order-settings', methods: [ 'GET' ])]
    public function __invoke(OrderSettings $settings, OrderSettingsView $view): JsonResponse {
        return $this->json($view->create($settings));
    }
}
