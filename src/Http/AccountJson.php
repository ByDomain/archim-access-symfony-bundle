<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\PartyId;
use ArchIM\Access\ReadModel\AccountRecord;
use ArchIM\Access\ReadModel\GrantRecord;
use ArchIM\RuntimeSymfonyBundle\Http\HttpApi;
use ArchIM\RuntimeSymfonyBundle\Http\JsonBody;
use ArchIM\RuntimeSymfonyBundle\Http\MalformedRequest;
use Symfony\Component\HttpFoundation\Request;

/** Accounts as Access's API answers them (`Account` in its OpenAPI definition), and what its requests carry. */
final class AccountJson
{
    /** @return array<string, mixed> */
    public static function account(AccountRecord $account): array
    {
        return [
            'accountId' => $account->accountId,
            'kind' => $account->kind,
            'issuer' => $account->issuer,
            'subject' => $account->subject,
            'status' => $account->status,
            'partyId' => $account->partyId,
            'registeredAt' => HttpApi::moment($account->registeredAt),
            'grants' => array_map(static fn(GrantRecord $grant): array => [
                'role' => $grant->role,
                'resource' => $grant->resourceKind === null ? null : ['kind' => $grant->resourceKind, 'id' => $grant->resourceId],
                'grantedAt' => HttpApi::moment($grant->grantedAt),
            ], $account->grants),
        ];
    }

    /**
     * @param list<AccountRecord> $accounts
     *
     * @return array{accounts: list<array<string, mixed>>}
     */
    public static function accounts(array $accounts): array
    {
        return ['accounts' => array_map(self::account(...), $accounts)];
    }

    /** The party a request names: a UUID, or it cannot be read. */
    public static function partyId(string $partyId, string $field): PartyId
    {
        try {
            return PartyId::ofString($partyId);
        } catch (\InvalidArgumentException) {
            throw new MalformedRequest(\sprintf('%s is a UUID, not %s', $field, $partyId));
        }
    }

    /** The party a request may name, when it does. */
    public static function optionalPartyId(JsonBody $body, string $field): ?PartyId
    {
        $partyId = $body->optionalString($field);

        return $partyId === null ? null : self::partyId($partyId, $field);
    }

    /** The query of a request, each parameter given once, read as the fields of a body. */
    public static function query(Request $request): JsonBody
    {
        foreach ($request->query->all() as $parameter => $value) {
            if (!\is_string($value)) {
                throw new MalformedRequest(\sprintf('%s must be a single value', $parameter));
            }
        }

        /** @var array<string, string> $parameters */
        $parameters = $request->query->all();

        return JsonBody::fromFields($parameters);
    }
}
