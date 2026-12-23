<?php

namespace App\Controller\Api;

use App\Repository\StudentRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetStudentAction extends AbstractController {

    #[Route('/api/students/by-external-id/{externalId}', methods: [ 'GET' ])]
    public function __invoke(
        string $externalId,
        StudentRepositoryInterface $studentRepository
    ): JsonResponse {
        $student = $studentRepository->findOneByExternalId($externalId) ?? throw $this->createNotFoundException();

        return $this->json($student);
    }
}
