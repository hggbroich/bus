<?php

namespace App\Tests\Functional\Api;

use App\Entity\PaymentInterval;
use App\Entity\Ticket;

class GetTicketsActionTest extends ApiTestCase {

    /**
     * The bus company names a product only, so reading tells which ticket and payment interval it stands for.
     */
    public function testTicketsNameTheirProducts(): void {
        $paymentInterval = $this->em()->getRepository(PaymentInterval::class)->findOneBy([ 'name' => 'monatlich' ]);
        $ticket = $this->em()->getRepository(Ticket::class)->findOneBy([ 'priority' => 1 ]);

        $tickets = array_column($this->requestApi('/api/tickets'), null, 'id');

        $this->assertCount(2, $tickets);
        $this->assertSameJson([
            'id' => $ticket->getId(),
            'uuid' => $ticket->getUuid(),
            'name' => '2. Kind',
            'description' => 'Ticket 2. Kind',
            'priority' => 1,
            'defaultExternalId' => 'T1',
            'paymentIntervals' => [
                [ 'externalId' => 'T1M', 'paymentInterval' => $this->expectedPaymentInterval($paymentInterval) ]
            ]
        ], $tickets[$ticket->getId()]);
    }

    /**
     * Tickets refer to a payment interval by its ID, so the list must name it even if no student has it.
     */
    public function testPaymentIntervalsHaveIds(): void {
        $yearly = new PaymentInterval();
        $yearly->name = 'jährlich';
        $this->em()->persist($yearly);
        $this->em()->flush();

        $paymentIntervals = array_column($this->requestApi('/api/payment-intervals'), 'name', 'id');

        $this->assertCount(2, $paymentIntervals);
        $this->assertSame('jährlich', $paymentIntervals[$yearly->getId()]);
    }
}
