<?php

namespace App\Controller\Profile;

use App\Api\Checksum;
use App\Doctrine\LockingTransaction;
use App\Entity\Student;
use App\Form\StudentType;
use App\Repository\StudentRepositoryInterface;
use App\Security\Voter\ProfileVoter;
use Doctrine\DBAL\Exception\RetryableException;
use SchulIT\CommonBundle\Http\Attribute\ForbiddenRedirect;
use SchulIT\CommonBundle\Http\Attribute\NotFoundRedirect;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class UpdateProfileAction extends AbstractController {

    #[NotFoundRedirect(redirectRoute: 'profile', flashMessage: 'profile.not_found')]
    #[ForbiddenRedirect(redirectRoute: 'profile', flashMessage: 'profile.not_found')]
    #[Route('/profile/{uuid}', name: 'update_profile')]
    public function __invoke(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Student $student,
        Request $request,
        StudentRepositoryInterface $studentRepository,
        Checksum $checksum,
        LockingTransaction $transaction
    ): Response {
        $this->denyAccessUnlessGranted(ProfileVoter::Update, $student);

        if(!$request->isMethod('POST')) {
            return $this->updateProfile($student, $request, $studentRepository, $checksum);
        }

        try {
            // The student stays locked from comparing the checksum to saving, so no change slips in between
            return $transaction->run(function() use($student, $request, $studentRepository, $checksum): Response {
                if($studentRepository->findOneByExternalIdForUpdate($student->getExternalId()) === null) {
                    throw $this->createNotFoundException();
                }

                return $this->updateProfile($student, $request, $studentRepository, $checksum);
            });
        } catch(RetryableException) {
            $this->addFlash('error', 'profile.update.locked');

            return $this->redirectToRoute('update_profile', [
                'uuid' => $student->getUuid()
            ]);
        }
    }

    private function updateProfile(Student $student, Request $request, StudentRepositoryInterface $studentRepository, Checksum $checksum): Response {
        $currentChecksum = $checksum->forStudent($student);

        // The form sends all fields back, so an outdated one would undo what the school changed in the meantime.
        if($request->isMethod('POST') && $request->request->getString('checksum') !== $currentChecksum) {
            $this->addFlash('error', 'profile.update.outdated');

            return $this->redirectToRoute('update_profile', [
                'uuid' => $student->getUuid()
            ]);
        }

        $form = $this->createForm(StudentType::class, $student);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $studentRepository->persist($student);
            $this->addFlash('success', 'profile.update.success');

            return $this->redirectToRoute('profile');
        }

        return $this->render('profile/update.html.twig', [
            'form' => $form->createView(),
            'student' => $student,
            'checksum' => $currentChecksum
        ]);
    }
}
