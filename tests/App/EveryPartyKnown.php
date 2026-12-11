<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\App;

use ArchIM\Access\AccessReferences;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\Grant;
use ArchIM\Access\PublishedLanguage\PartyId;
use ArchIM\Access\PublishedLanguage\Permission;
use ArchIM\Access\PublishedLanguage\RoleName;

/** An application's own references, named as Access's port. */
final class EveryPartyKnown implements AccessReferences
{
    public function isPartyKnown(PartyId $party): bool
    {
        return true;
    }

    public function isRoleDefined(RoleName $role): bool
    {
        return false;
    }

    public function holdsPermissionsOf(AccountId $account, Grant $grant): bool
    {
        return false;
    }

    public function holdsEverywhere(AccountId $account, array $permissions): bool
    {
        return false;
    }

    public function isRoleGranted(RoleName $role): bool
    {
        return false;
    }

    public function isPermissionCatalogued(Permission $permission): bool
    {
        return false;
    }

    public function rolesHolding(array $permissions): array
    {
        return [];
    }
}
