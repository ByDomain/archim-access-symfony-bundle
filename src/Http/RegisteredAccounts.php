<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\AccountRecord;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The account a path names, and the moment a request is carried out at. */
final readonly class RegisteredAccounts
{
    public function __construct(
        private AccessQueriesGateway $queries,
        private EcotoneClockInterface $clock,
    ) {}

    /** A path naming no registered account, or not an account id at all, names nothing: `404`. */
    public function named(string $accountId): AccountRecord
    {
        try {
            $id = AccountId::ofString($accountId);
        } catch (\InvalidArgumentException) {
            throw self::notFound($accountId);
        }

        return $this->queries->account($id) ?? throw self::notFound($accountId);
    }

    /** The account `$id` names, which a change just carried out has registered. */
    public function registered(AccountId $id): AccountRecord
    {
        return $this->queries->account($id) ?? throw new \LogicException(\sprintf('Account %s was registered but cannot be read', $id));
    }

    /** Now, in UTC, from the kernel's clock. */
    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function notFound(string $accountId): NotFoundHttpException
    {
        return new NotFoundHttpException(\sprintf('Account %s is not registered', $accountId));
    }
}
