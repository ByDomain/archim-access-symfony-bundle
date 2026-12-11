<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\AccountStatus;
use ArchIM\Access\PublishedLanguage\Command\ActivateAccount;
use ArchIM\Access\PublishedLanguage\Command\LinkAccountToParty;
use ArchIM\Access\PublishedLanguage\Command\ResetCredentials;
use ArchIM\Access\PublishedLanguage\Command\SuspendAccount;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use ArchIM\RuntimeSymfonyBundle\Http\JsonBody;
use ArchIM\RuntimeSymfonyBundle\Http\MalformedRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * An administrator's changes of one account: `PUT /access/v1/accounts/{accountId}/party`, `PUT .../status` and
 * `POST .../credentials-reset`. The first two are safe to repeat: Access records nothing when the account already is
 * as asked.
 */
final readonly class AccountChangesController
{
    public function __construct(
        private AccountGateway $accounts,
        private Callers $callers,
        private RegisteredAccounts $registered,
    ) {}

    /** The account acts for the party (one Access knows from Party's events) from now on. */
    public function party(string $accountId, Request $request, #[CurrentUser] ?UserInterface $caller): Response
    {
        $account = $this->account($accountId, $caller);
        $link = new LinkAccountToParty($account, AccountJson::partyId(JsonBody::of($request)->string('partyId'), 'partyId'), $this->registered->now());
        ConcurrentChange::retried(fn() => $this->accounts->linkToParty($link));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** `active` activates the account, after awaiting activation or a suspension; `suspended` denies it everywhere. */
    public function status(string $accountId, Request $request, #[CurrentUser] ?UserInterface $caller): Response
    {
        $account = $this->account($accountId, $caller);
        $status = JsonBody::of($request)->string('status');
        $now = $this->registered->now();
        ConcurrentChange::retried(fn() => match (AccountStatus::tryFrom($status)) {
            AccountStatus::ACTIVE => $this->accounts->activate(new ActivateAccount($account, $now)),
            AccountStatus::SUSPENDED => $this->accounts->suspend(new SuspendAccount($account, $now)),
            default => throw new MalformedRequest(\sprintf('Unknown status %s; an account is set active or suspended', $status)),
        });

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * The issuer's provider sends the person a reset of their credentials, after the request is answered (`202`);
     * a machine client's, and a person's of an issuer without a provider directory, are managed at the provider
     * (`422`).
     */
    public function resetCredentials(string $accountId, #[CurrentUser] ?UserInterface $caller): Response
    {
        $reset = new ResetCredentials($this->account($accountId, $caller), $this->registered->now());
        ConcurrentChange::retried(fn() => $this->accounts->resetCredentials($reset));

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    /** The caller may manage accounts, and the path names one: the caller is checked first, so a path tells it nothing. */
    private function account(string $accountId, ?UserInterface $caller): AccountId
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS);

        return AccountId::ofString($this->registered->named($accountId)->accountId);
    }
}
