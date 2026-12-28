<?php

namespace App\Audit;

use Override;
use ReflectionClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Background processes such as continuing orders are recorded with the name of their message.
 */
readonly class AuditOriginMiddleware implements MiddlewareInterface {

    public function __construct(private AuditSecurityProvider $securityProvider) { }

    #[Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope {
        return $this->securityProvider->handleMessage(
            new ReflectionClass($envelope->getMessage())->getShortName(),
            fn(): Envelope => $stack->next()->handle($envelope, $stack)
        );
    }
}
