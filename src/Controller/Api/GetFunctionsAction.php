<?php

namespace App\Controller\Api;

use App\Security\Voter\ApiWriteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The software of the school is updated independently of the portal. It asks here what it can offer, instead of finding
 * out by requests that fail. A function missing here is unknown to the portal, one set to false is not allowed for the
 * token.
 */
class GetFunctionsAction extends AbstractController {

    /**
     * Each function with the right it needs. The names must stay, as the software of the school looks for them.
     */
    private const array Functions = [
        'readSchoolYear' => 'ROLE_USER',
        'readSingleRecords' => 'ROLE_USER',
        'readProducts' => 'ROLE_USER',
        'readOrderSettings' => 'ROLE_USER',
        'readOrderCheck' => 'ROLE_USER',
        'changeOrders' => ApiWriteVoter::WRITE,
        'changeStudents' => ApiWriteVoter::WRITE,
        'clearStudentEmail' => ApiWriteVoter::WRITE,
        'createStudents' => ApiWriteVoter::CREATE_AND_DELETE,
        'deleteStudents' => ApiWriteVoter::CREATE_AND_DELETE,
        'createFareLevels' => ApiWriteVoter::CREATE_AND_DELETE,
        'createOrders' => ApiWriteVoter::CREATE_AND_DELETE,
        'deleteOrders' => ApiWriteVoter::CREATE_AND_DELETE,
        'changeSchoolYearOfOrders' => ApiWriteVoter::CREATE_AND_DELETE,
        'excludeFromContinuation' => ApiWriteVoter::WRITE,
        'readContinuation' => 'ROLE_USER',
        'startContinuation' => ApiWriteVoter::CREATE_AND_DELETE,
        'startOrderCheck' => ApiWriteVoter::WRITE,
        'changeOrderSettings' => ApiWriteVoter::CHANGE_SETTINGS
    ];

    #[Route('/api/functions', methods: [ 'GET' ])]
    public function __invoke(): JsonResponse {
        return $this->json(array_map(fn(string $right): bool => $this->isGranted($right), self::Functions));
    }
}
