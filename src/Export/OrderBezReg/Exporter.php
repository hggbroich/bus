<?php

namespace App\Export\OrderBezReg;

use App\Entity\Order;
use App\Entity\Student;
use App\Repository\OrderRepositoryInterface;
use App\Repository\StudentRepositoryInterface;
use League\Csv\Bom;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

readonly class Exporter {
    public function __construct(
        private StudentRepositoryInterface $studentRepository,
        private OrderRepositoryInterface $orderRepository,
    ) {

    }

    public function export(ExportRequest $request): Response {
        $csv = Writer::from('php://temp', 'w');
        $csv->setDelimiter($request->delimiter);
        $csv->setEscape('');
        $csv->setOutputBOM(Bom::Utf8);

        $headers = [
            'Schueler_ID',
            'Entf. öffentliche Schule',
            'Entf. Schule',
            'Haltestelle',
            'SGBXIII',
            'Ticket',
            'Name öffentliche Schule',
            'Schulnummer öffentliche Schule',
        ];

        $csv->insertOne($headers);

        foreach($this->studentRepository->findAllByStatus($request->status) as $student) {
            $order = $this->orderRepository->findForStudentInSchoolYear($student, $request->schoolYear);
            // The order keeps what the ticket was granted for in its school year. The student may have moved since, and
            // the route from the new address does not fit the order.
            $source = $order ?? $student;
            $isRouteOfStudentValid = $order === null || $order->hasAddressOf($student);
            $publicSchoolSource = $this->getPublicSchoolSource($order, $student, $isRouteOfStudentValid);
            $stop = $order?->getStop() ?? ($isRouteOfStudentValid ? $student->getStop() : null);

            $csv->insertOne([
                $student->getExternalId(),
                $publicSchoolSource->getConfirmedDistanceToPublicSchool(),
                $this->getDistanceToSchool($order, $student, $isRouteOfStudentValid),
                $stop?->getName(),
                $source->isSgb12() ? 'true' : 'false',
                $order?->getTicket()?->getName(),
                $publicSchoolSource->getPublicSchool()?->getName(),
                $publicSchoolSource->getPublicSchool()?->getSchoolNumber()
            ]);
        }

        $response = new Response($csv->toString());
        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'bezreg.csv'));

        return $response;
    }

    /**
     * Parents may order before the school has checked which public school is the nearest, so an order without a confirmed
     * distance takes what was confirmed since. School and distance come from the same source, as a distance only fits
     * the school it was measured to.
     */
    private function getPublicSchoolSource(Order|null $order, Student $student, bool $isRouteOfStudentValid): Order|Student {
        if($order === null) {
            return $student;
        }

        if(!$isRouteOfStudentValid) {
            return $order;
        }

        if($order->getPublicSchool() === null) {
            return $student;
        }

        $isConfirmedSince = $order->getConfirmedDistanceToPublicSchool() <= 0
            && $student->getPublicSchool() !== null
            && $student->getConfirmedDistanceToPublicSchool() > 0;

        return $isConfirmedSince ? $student : $order;
    }

    private function getDistanceToSchool(Order|null $order, Student $student, bool $isRouteOfStudentValid): float {
        if($order === null || ($isRouteOfStudentValid && $order->getConfirmedDistanceToSchool() <= 0)) {
            return $student->getConfirmedDistanceToSchool();
        }

        return $order->getConfirmedDistanceToSchool();
    }
}
