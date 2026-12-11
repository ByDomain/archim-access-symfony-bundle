<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\AccountStatus;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\PermissionGrantRecord;
use ArchIM\Access\TrustedIssuers;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\User\OidcUser;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Who calls Access's API, and what it may do there (ADR 0017). The application's firewall validates the access token
 * and gives its claims; Access decides from its own read model, which it owns, so it needs no projection of its own
 * events: the caller's issuer is trusted, its account is active and holds one of the permissions asked for everywhere
 * (a grant on one resource does not give Access's permissions). Anything less is `403`, without saying why.
 */
final readonly class Callers
{
    public function __construct(
        private AccessQueriesGateway $queries,
        private TrustedIssuers $trustedIssuers,
    ) {}

    /**
     * The issuer and the subject of the caller's access token; `401` without a token the firewall validated, or with
     * one naming no issuer. An `OidcUser` always has a subject (`sub`).
     *
     * @return array{Issuer, Subject}
     */
    public function identity(?UserInterface $caller): array
    {
        if (!$caller instanceof OidcUser) {
            throw new BearerTokenRequired();
        }
        $issuer = $caller->getAdditionalClaims()['iss'] ?? null;
        if (!\is_string($issuer) || $issuer === '') {
            throw new BearerTokenRequired('The access token names no issuer');
        }

        return [Issuer::of($issuer), Subject::of((string) $caller->getSub())];
    }

    /** The caller's issuer is one Access trusts; `403` otherwise. */
    public function trusted(?UserInterface $caller): void
    {
        [$issuer] = $this->identity($caller);
        if (!$this->trustedIssuers->trusts($issuer)) {
            throw new AccessDeniedHttpException(\sprintf('Issuer %s is not trusted', $issuer));
        }
    }

    /** The caller's account, active and holding one of `$permissions` everywhere; `403` otherwise. */
    public function authorised(?UserInterface $caller, string ...$permissions): AccountId
    {
        $this->trusted($caller);
        $account = AccountId::of(...$this->identity($caller));
        if ($this->queries->account($account)?->status !== AccountStatus::ACTIVE->value) {
            throw new AccessDeniedHttpException(\sprintf('Account %s is not active, or not registered', $account));
        }
        $held = array_any(
            $this->queries->permissionsOf($account),
            static fn(PermissionGrantRecord $grant): bool => $grant->resourceKind === null && \in_array($grant->permission, $permissions, true),
        );
        if (!$held) {
            throw new AccessDeniedHttpException(\sprintf('Account %s holds none of %s', $account, implode(', ', $permissions)));
        }

        return $account;
    }
}
