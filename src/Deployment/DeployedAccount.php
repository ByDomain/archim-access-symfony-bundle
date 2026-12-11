<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\PartyId;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\PublishedLanguage\Subject;

/**
 * An account a deployment needs from the start: the first administrator, or a machine client, with the roles it holds
 * everywhere and, for a client acting for an organization, its party.
 */
final readonly class DeployedAccount
{
    /** @param list<RoleName> $roles */
    public function __construct(
        public Issuer $issuer,
        public Subject $subject,
        public AccountKind $kind,
        public array $roles,
        public ?PartyId $party = null,
    ) {}

    /** Whether it holds the shipped administrator, which administers Access. */
    public function administers(): bool
    {
        return array_any($this->roles, static fn(RoleName $role): bool => $role->name === RoleName::ADMINISTRATOR);
    }

    public function __toString(): string
    {
        return \sprintf('%s %s of %s', $this->kind->value, $this->subject->value, $this->issuer->value);
    }
}
