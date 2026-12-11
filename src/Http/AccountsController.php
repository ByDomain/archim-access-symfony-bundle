<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\AccountStatus;
use ArchIM\Access\PublishedLanguage\Command\RegisterAccount;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\AccountRecord;
use ArchIM\Access\ReadModel\FindAccounts;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use ArchIM\RuntimeSymfonyBundle\Http\Conflict;
use ArchIM\RuntimeSymfonyBundle\Http\JsonBody;
use ArchIM\RuntimeSymfonyBundle\Http\MalformedRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `GET /access/v1/accounts`, `GET /access/v1/accounts/{accountId}` and `POST /access/v1/accounts`: the accounts, read
 * by whoever may manage them or grant roles, and registered by an administrator (ADR 0017).
 */
final readonly class AccountsController
{
    public const int DEFAULT_LIMIT = 100;
    public const int MAX_LIMIT = 500;

    public function __construct(
        private AccountGateway $accounts,
        private AccessQueriesGateway $queries,
        private Callers $callers,
        private RegisteredAccounts $registered,
        private UrlGeneratorInterface $urls,
    ) {}

    public function accounts(Request $request, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS, AccessPermissions::GRANT);
        $query = AccountJson::query($request);
        $status = $query->optionalString('status');

        return new JsonResponse(AccountJson::accounts($this->queries->accounts(new FindAccounts(
            $status === null ? null : (AccountStatus::tryFrom($status) ?? throw new MalformedRequest(\sprintf('Unknown status %s; the statuses are awaiting_activation, active, suspended', $status))),
            AccountJson::optionalPartyId($query, 'partyId'),
            self::number($query->optionalString('limit'), 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT,
            self::number($query->optionalString('offset'), 'offset', 0, \PHP_INT_MAX) ?? 0,
        ))));
    }

    public function account(string $accountId, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS, AccessPermissions::GRANT);

        return new JsonResponse(AccountJson::account($this->registered->named($accountId)));
    }

    /**
     * Registers the subject of a trusted issuer, a person or a machine client, active at once. Safe to repeat: an
     * account already registered with the same data is answered as it is, `200`, and activated if it awaits activation
     * since its first sign-in; with another kind, or acting for another party, the request is a conflict. A suspended
     * account stays suspended.
     */
    public function register(Request $request, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS);
        $body = JsonBody::of($request);
        $kind = AccountKind::tryFrom($body->string('kind')) ?? throw new MalformedRequest(\sprintf('Unknown kind %s; the kinds are person, client', $body->string('kind')));
        $register = new RegisterAccount(
            Issuer::of($body->string('issuer')),
            Subject::of($body->string('subject')),
            $kind,
            $this->registered->now(),
            AccountJson::optionalPartyId($body, 'partyId'),
        );

        // read, compared and registered at every attempt: a registration refused for one carried out meanwhile is
        // answered as a repeat, `200`, or as a conflict, `409`
        $existing = ConcurrentChange::retried(function () use ($register): ?AccountRecord {
            $existing = $this->queries->account($register->accountId);
            if ($existing !== null) {
                self::assertSame($existing, $register);
            }
            $this->accounts->register($register);

            return $existing;
        });
        $account = $this->registered->registered($register->accountId);

        return $existing !== null
            ? new JsonResponse(AccountJson::account($account), Response::HTTP_OK)
            : new JsonResponse(AccountJson::account($account), Response::HTTP_CREATED, [
                'Location' => $this->urls->generate(AccessRoutes::ACCOUNT, ['accountId' => (string) $register->accountId]),
            ]);
    }

    /** As Access compares a repeated registration: the kind, and the party when the request names one. */
    private static function assertSame(AccountRecord $existing, RegisterAccount $register): void
    {
        if ($existing->kind !== $register->kind->value || ($register->party !== null && $existing->partyId !== (string) $register->party)) {
            throw new Conflict(\sprintf('Account %s is already registered with other data', $existing->accountId));
        }
    }

    private static function number(?string $value, string $name, int $min, int $max): ?int
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/^(0|[1-9][0-9]{0,17})$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new MalformedRequest($max === \PHP_INT_MAX
                ? \sprintf('%s must be a whole number from %d', $name, $min)
                : \sprintf('%s must be a whole number from %d to %d', $name, $min, $max));
        }

        return (int) $value;
    }
}
