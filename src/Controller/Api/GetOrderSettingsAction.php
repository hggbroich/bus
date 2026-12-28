<?php

namespace App\Controller\Api;

use App\Settings\OrderSettings;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetOrderSettingsAction extends AbstractController {

    /**
     * The school calculates tickets and claims itself, so it needs the rules of the portal. They belong to the school year
     * named, as the portal keeps one set of settings only.
     */
    #[Route('/api/order-settings', methods: [ 'GET' ])]
    public function __invoke(OrderSettings $settings): JsonResponse {
        return $this->json([
            'schoolYear' => $settings->schoolYear,
            'windowStart' => $settings->windowStart,
            'windowEnd' => $settings->windowEnd,
            'checkWindowStart' => $settings->checkWindowStart,
            'checkWindowEnd' => $settings->checkWindowEnd,
            'effectiveDate' => $settings->effectiveDate,
            'legalAge' => $settings->legalAge,
            'minimumDistanceSekI' => $settings->minimumDistanceSekI,
            'minimumDistanceSekII' => $settings->minimumDistanceSekII,
            'sekIIGrades' => array_values($settings->sekIIGrades),
            'requiredStatusForOrder' => array_values($settings->requiredStatusForOrder),
            'followUpStrategy' => new ReflectionClass($settings->followUpStrategy)->getShortName(),
            'assignmentStrategy' => new ReflectionClass($settings->assignmentStrategy)->getShortName(),
            'school' => $settings->school
        ]);
    }
}
