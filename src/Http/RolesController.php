<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\Command\ChangeRolePermissions;
use ArchIM\Access\PublishedLanguage\Command\DefineRole;
use ArchIM\Access\PublishedLanguage\Command\RemoveRole;
use ArchIM\Access\PublishedLanguage\Permission;
use ArchIM\Access\PublishedLanguage\RoleGateway;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\RoleRecord;
use ArchIM\RuntimeSymfonyBundle\Http\ConcurrentChange;
use ArchIM\RuntimeSymfonyBundle\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `GET /access/v1/roles`, `GET`, `PUT` and `DELETE /access/v1/roles/{role}`: the roles, named sets of the modules'
 * permissions, read by whoever may manage accounts or grant roles, and defined, changed and removed by an
 * administrator (ADR 0017). The caller puts into a role only permissions it holds itself, everywhere (`422`
 * otherwise); the administrator keeps Access's own permissions.
 */
final readonly class RolesController
{
    public function __construct(
        private RoleGateway $roles,
        private AccessQueriesGateway $queries,
        private Callers $callers,
        private RegisteredAccounts $registered,
        private UrlGeneratorInterface $urls,
    ) {}

    public function roles(#[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS, AccessPermissions::GRANT);

        return new JsonResponse(['roles' => array_map(self::json(...), $this->queries->roles())]);
    }

    public function role(string $role, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS, AccessPermissions::GRANT);

        return new JsonResponse(self::json($this->defined($role) ?? throw new NotFoundHttpException(\sprintf('Role %s is not defined', $role))));
    }

    /**
     * Defines the role with the permissions (`201`), or makes them its permissions, all of them (`200`). Safe to
     * repeat: a role already holding them is answered as it is. Decided anew at every attempt of a change refused
     * concurrently.
     */
    public function put(string $role, Request $request, #[CurrentUser] ?UserInterface $caller): JsonResponse
    {
        $by = $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS);
        $name = RoleName::of($role);
        $permissions = array_map(Permission::of(...), JsonBody::of($request)->requiredStrings('permissions'));
        $now = $this->registered->now();

        $defined = ConcurrentChange::retried(function () use ($name, $permissions, $now, $by): bool {
            if ($this->defined($name->name) === null) {
                $this->roles->define(new DefineRole($name, $permissions, $now, $by));

                return false;
            }
            $this->roles->changePermissions(new ChangeRolePermissions($name, $permissions, $now, $by));

            return true;
        });
        $json = self::json($this->defined($name->name) ?? throw new \LogicException(\sprintf('Role %s was defined but cannot be read', $name)));

        return $defined
            ? new JsonResponse($json, Response::HTTP_OK)
            : new JsonResponse($json, Response::HTTP_CREATED, ['Location' => $this->urls->generate(AccessRoutes::ROLE, ['role' => $name->name])]);
    }

    /** The role is no longer defined; a role not defined changes nothing. A shipped or granted role stays (`422`). */
    public function remove(string $role, #[CurrentUser] ?UserInterface $caller): Response
    {
        $this->callers->authorised($caller, AccessPermissions::MANAGE_ACCOUNTS);
        $remove = new RemoveRole(RoleName::of($role), $this->registered->now());
        ConcurrentChange::retried(fn() => $this->roles->remove($remove));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function defined(string $role): ?RoleRecord
    {
        return array_find($this->queries->roles(), static fn(RoleRecord $defined): bool => $defined->role === $role);
    }

    /** @return array{role: string, permissions: list<string>, shipped: bool} */
    private static function json(RoleRecord $role): array
    {
        return ['role' => $role->role, 'permissions' => $role->permissions, 'shipped' => $role->shipped];
    }
}
