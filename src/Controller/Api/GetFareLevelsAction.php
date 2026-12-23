<?php

namespace App\Controller\Api;

use App\Repository\FareLevelRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class GetFareLevelsAction extends AbstractController {

    // The second path only serves clients that use its spelling already.
    #[Route('/api/fare-levels', methods: [ 'GET' ])]
    #[Route('/api/far-levels')]
    public function __invoke(
        FareLevelRepositoryInterface $fareLevelRepository
    ): JsonResponse{
        $levels = $fareLevelRepository->findAll();
        return $this->json($levels);
    }
}
