<?php

namespace App\Security\Voter;

use App\Entity\ApiAccessToken;
use App\Security\Firewall\ApiAccessTokenHandler;
use Override;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The right to write belongs to the token, not to its user, so an admin can allow it for a single token.
 */
class ApiWriteVoter extends Voter {

    public const string WRITE = 'API_WRITE';
    public const string CREATE_AND_DELETE = 'API_CREATE_AND_DELETE';
    public const string CHANGE_SETTINGS = 'API_CHANGE_SETTINGS';

    public function __construct(
        private readonly RequestStack $requestStack
    ) {

    }

    #[Override]
    protected function supports(string $attribute, mixed $subject): bool {
        return in_array($attribute, [ self::WRITE, self::CREATE_AND_DELETE, self::CHANGE_SETTINGS ], true);
    }

    #[Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, Vote|null $vote = null): bool {
        $accessToken = $this->requestStack->getMainRequest()?->attributes->get(ApiAccessTokenHandler::REQUEST_ATTRIBUTE);

        if(!$accessToken instanceof ApiAccessToken || !$accessToken->canWrite()) {
            return false;
        }

        return match($attribute) {
            self::CREATE_AND_DELETE => $accessToken->canCreateAndDelete(),
            self::CHANGE_SETTINGS => $accessToken->canChangeSettings(),
            default => true
        };
    }
}
