<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\Command\RegisterOnSignIn;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `GET /access/v1/me`: the account of the caller, the subject of the issuer that signed its access token, registered
 * just in time when Access does not know it yet (ADR 0017). The token is validated by the application's firewall with
 * the `oidc` token handler; Access trusts the issuers its configuration names, and registers nobody without a token.
 * It asks for no permission: any subject of a trusted issuer learns its own account, whatever its status.
 */
final readonly class MeController
{
    public function __construct(
        private AccountGateway $accounts,
        private Callers $callers,
        private RegisteredAccounts $registered,
    ) {}

    public function me(#[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->trusted($caller);
        [$issuer, $subject] = $this->callers->identity($caller);
        $signIn = new RegisterOnSignIn($issuer, $subject, $this->registered->now());
        ConcurrentChange::retried(fn() => $this->accounts->registerOnSignIn($signIn));

        return new JsonResponse(AccountJson::account($this->registered->registered(AccountId::of($issuer, $subject))));
    }
}
