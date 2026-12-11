<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\CataloguedPermissionRecord;
use ArchIM\Access\ReadModel\CatalogueRecord;
use ArchIM\RuntimeSymfonyBundle\Http\HttpApi;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `GET /access/v1/catalogues`: every module's permissions, as its app last sent them at its deploy, which is where a
 * user interface learns what roles can hold. Read only: a catalogue changes with its module's deploy, not over HTTP.
 */
final readonly class CataloguesController
{
    public function __construct(
        private AccessQueriesGateway $queries,
        private Callers $callers,
    ) {}

    public function catalogues(#[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS, AccessPermissions::GRANT);

        return new JsonResponse(['catalogues' => array_map(static fn(CatalogueRecord $catalogue): array => [
            'module' => $catalogue->module,
            'publishedAt' => HttpApi::moment($catalogue->publishedAt),
            'permissions' => array_map(static fn(CataloguedPermissionRecord $permission): array => [
                'permission' => $permission->permission,
                'description' => $permission->description,
                'defaultRoles' => $permission->defaultRoles,
                'resourceKinds' => $permission->resourceKinds,
            ], $catalogue->permissions),
        ], $this->queries->catalogues())]);
    }
}
