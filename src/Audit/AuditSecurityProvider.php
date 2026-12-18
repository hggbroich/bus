<?php

namespace App\Audit;

use DH\Auditor\Security\SecurityProviderInterface;
use Override;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Records where a change was made instead of the firewall. Parents and admins share a firewall, so the path tells
 * their pages apart. Changes made while handling a message carry its name, as a message may run within any request.
 */
class AuditSecurityProvider implements SecurityProviderInterface {

    public const string Parents = 'parents';
    public const string Admin = 'admin';
    public const string Api = 'api';
    public const string Console = 'console';

    private string|null $message = null;

    public function __construct(private readonly RequestStack $requestStack) { }

    #[Override]
    public function __invoke(): array {
        $request = $this->requestStack->getMainRequest();

        return [ $request?->getClientIp(), $this->getOrigin() ];
    }

    public function getOrigin(): string {
        return $this->message ?? $this->getOriginOfRequest($this->requestStack->getMainRequest());
    }

    public function handleMessage(string $message, callable $handle): mixed {
        $previous = $this->message;
        $this->message = $message;

        try {
            return $handle();
        } finally {
            $this->message = $previous;
        }
    }

    private function getOriginOfRequest(Request|null $request): string {
        if($request === null) {
            return self::Console;
        }

        $path = $request->getPathInfo();

        return match(true) {
            $path === '/api' || str_starts_with($path, '/api/') => self::Api,
            $path === '/admin' || str_starts_with($path, '/admin/') => self::Admin,
            default => self::Parents
        };
    }
}
