<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\Command\InviteAccount;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use ArchIM\RuntimeSymfonyBundle\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `POST /access/v1/invitations`: an administrator invites a person by email. The issuer's provider directory creates
 * or finds the user and sends the invitation, and Access registers the subject it answers, active; the address goes
 * to the provider only. Answered with the person's account, `200`: whether the provider knew the person before is the
 * provider's. Safe to repeat: the provider finds the user it created, and Access the account it registered. An issuer
 * without a provider directory is refused (`422`); its subjects are registered instead.
 */
final readonly class InvitationsController
{
    public function __construct(
        private AccountGateway $accounts,
        private Callers $callers,
        private RegisteredAccounts $registered,
    ) {}

    public function invite(Request $request, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS);
        $body = JsonBody::of($request);
        $invite = new InviteAccount(
            Issuer::of($body->string('issuer')),
            $body->string('email'),
            $this->registered->now(),
            AccountJson::optionalPartyId($body, 'partyId'),
        );

        return new JsonResponse(AccountJson::account($this->registered->registered(ConcurrentChange::retried(fn() => $this->accounts->invite($invite)))));
    }
}
