<?php

declare(strict_types=1);

use ArchIM\AccessSymfonyBundle\Http\AccessRoutes;
use ArchIM\AccessSymfonyBundle\Http\AccountChangesController;
use ArchIM\AccessSymfonyBundle\Http\AccountsController;
use ArchIM\AccessSymfonyBundle\Http\CataloguesController;
use ArchIM\AccessSymfonyBundle\Http\GrantsController;
use ArchIM\AccessSymfonyBundle\Http\InvitationsController;
use ArchIM\AccessSymfonyBundle\Http\MeController;
use ArchIM\AccessSymfonyBundle\Http\RolesController;
use ArchIM\RuntimeSymfonyBundle\Http\HttpApi;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Access's HTTP API, v1 (`api/openapi.yaml` in archim/access-contract), imported by the application:
 *
 *     archim_access:
 *         resource: '@ArchIMAccessBundle/config/routes.php'
 */
return static function (RoutingConfigurator $routes): void {
    $api = $routes->collection('archim_access_')->prefix(AccessRoutes::PREFIX)->defaults(HttpApi::DEFAULTS);
    $api->add('me', '/me')->controller([MeController::class, 'me'])->methods(['GET']);

    $api->add('accounts', '/accounts')->controller([AccountsController::class, 'accounts'])->methods(['GET']);
    $api->add('register', '/accounts')->controller([AccountsController::class, 'register'])->methods(['POST']);
    $api->add('account', '/accounts/{accountId}')->controller([AccountsController::class, 'account'])->methods(['GET']);
    $api->add('account_party', '/accounts/{accountId}/party')->controller([AccountChangesController::class, 'party'])->methods(['PUT']);
    $api->add('account_status', '/accounts/{accountId}/status')->controller([AccountChangesController::class, 'status'])->methods(['PUT']);
    $api->add('credentials_reset', '/accounts/{accountId}/credentials-reset')->controller([AccountChangesController::class, 'resetCredentials'])->methods(['POST']);

    // a grant everywhere, and on one resource, whose id may hold any character, a slash too (encoded as %2F)
    $api->add('grant', '/accounts/{accountId}/grants/{role}')->controller([GrantsController::class, 'grant'])->methods(['PUT']);
    $api->add('revoke', '/accounts/{accountId}/grants/{role}')->controller([GrantsController::class, 'revoke'])->methods(['DELETE']);
    $api->add('grant_on', '/accounts/{accountId}/grants/{role}/{resourceKind}/{resourceId}')->controller([GrantsController::class, 'grant'])->methods(['PUT'])->requirements(['resourceId' => '.+']);
    $api->add('revoke_on', '/accounts/{accountId}/grants/{role}/{resourceKind}/{resourceId}')->controller([GrantsController::class, 'revoke'])->methods(['DELETE'])->requirements(['resourceId' => '.+']);

    $api->add('roles', '/roles')->controller([RolesController::class, 'roles'])->methods(['GET']);
    $api->add('role', '/roles/{role}')->controller([RolesController::class, 'role'])->methods(['GET']);
    $api->add('role_put', '/roles/{role}')->controller([RolesController::class, 'put'])->methods(['PUT']);
    $api->add('role_remove', '/roles/{role}')->controller([RolesController::class, 'remove'])->methods(['DELETE']);
    $api->add('catalogues', '/catalogues')->controller([CataloguesController::class, 'catalogues'])->methods(['GET']);

    $api->add('invitations', '/invitations')->controller([InvitationsController::class, 'invite'])->methods(['POST']);
};
