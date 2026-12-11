<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\Command\GrantRole;
use ArchIM\Access\PublishedLanguage\Command\RevokeRole;
use ArchIM\Access\PublishedLanguage\Grant;
use ArchIM\Access\PublishedLanguage\Resource;
use ArchIM\Access\PublishedLanguage\ResourceKind;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `PUT` and `DELETE /access/v1/accounts/{accountId}/grants/{role}`, everywhere, and
 * `.../grants/{role}/{resourceKind}/{resourceId}`, on one resource: the account holds the grant afterwards, or does
 * not. Each is safe to repeat: Access records nothing when the account already is as asked. A role that is not
 * defined cannot be granted (`422`), and can always be revoked. The caller grants only what it holds itself: every
 * permission of the role, everywhere or on the resource (`422` otherwise), so `access.grant` alone escalates nothing.
 */
final readonly class GrantsController
{
    public function __construct(
        private AccountGateway $accounts,
        private Callers $callers,
        private RegisteredAccounts $registered,
    ) {}

    public function grant(string $accountId, string $role, #[CurrentUser] ?UserInterface $caller, ?string $resourceKind = null, ?string $resourceId = null): Response
    {
        $grantedBy = $this->callers->authorised($caller, AccessPermissions::GRANT);
        $account = AccountId::ofString($this->registered->named($accountId)->accountId);
        $grant = new GrantRole($account, self::grantOf($role, $resourceKind, $resourceId), $this->registered->now(), $grantedBy);
        ConcurrentChange::retried(fn() => $this->accounts->grant($grant));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    public function revoke(string $accountId, string $role, #[CurrentUser] ?UserInterface $caller, ?string $resourceKind = null, ?string $resourceId = null): Response
    {
        $account = $this->account($accountId, $caller);
        $revoke = new RevokeRole($account, self::grantOf($role, $resourceKind, $resourceId), $this->registered->now());
        ConcurrentChange::retried(fn() => $this->accounts->revoke($revoke));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** The caller may grant roles, and the path names an account: the caller is checked first. */
    private function account(string $accountId, ?UserInterface $caller): AccountId
    {
        $this->callers->authorised($caller, AccessPermissions::GRANT);

        return AccountId::ofString($this->registered->named($accountId)->accountId);
    }

    private static function grantOf(string $role, ?string $resourceKind, ?string $resourceId): Grant
    {
        return $resourceKind === null || $resourceId === null
            ? Grant::everywhere(RoleName::of($role))
            : Grant::on(RoleName::of($role), Resource::of(ResourceKind::of($resourceKind), $resourceId));
    }
}
