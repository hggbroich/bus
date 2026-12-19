<?php

namespace App\Security\Firewall;

use App\Repository\ApiAccessTokenRepositoryInterface;
use Override;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

readonly class ApiAccessTokenHandler implements AccessTokenHandlerInterface {

    /**
     * Keeps the token of the request, as rights like writing belong to the token and not to its user.
     */
    public const string REQUEST_ATTRIBUTE = '_api_access_token';

    public function __construct(
        private ApiAccessTokenRepositoryInterface $repository,
        private RequestStack $requestStack
    ) {

    }

    #[Override]
    public function getUserBadgeFrom(#[SensitiveParameter] string $accessToken): UserBadge {
        $accessToken = $this->repository->findOneByAccessToken($accessToken);

        if($accessToken === null) {
            throw new BadCredentialsException('Invalid API token.');
        }

        $this->requestStack->getMainRequest()?->attributes->set(self::REQUEST_ATTRIBUTE, $accessToken);

        return new UserBadge($accessToken->getUser()->getUuid());
    }
}
