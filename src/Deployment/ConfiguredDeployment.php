<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\PartyId;
use ArchIM\Access\PublishedLanguage\PermissionCatalogueGateway;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\RuntimeSymfonyBundle\Installation\Installations;
use Assert\Assertion;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;

/**
 * The accounts of `archim_access.deployment`, built when the container makes the service, so that they may come from
 * the environment of a container compiled when its image was built: the machine clients as one JSON list.
 */
final class ConfiguredDeployment
{
    private const array CLIENT_KEYS = ['issuer', 'subject', 'roles', 'party'];

    /** @param list<array{issuer: string, subject: string}> $administrators */
    public static function deployment(PermissionCatalogueGateway $catalogues, AccountGateway $accounts, Installations $installations, EcotoneClockInterface $clock, array $administrators, mixed $machineClients): AccessDeployment
    {
        return new AccessDeployment($catalogues, $accounts, $installations, $clock, self::accounts($administrators, $machineClients));
    }

    /**
     * @param list<array{issuer: string, subject: string}> $administrators
     *
     * @return list<DeployedAccount> the administrators, holding `administrator`, then the machine clients
     */
    public static function accounts(array $administrators, mixed $machineClients): array
    {
        $accounts = array_map(static fn(array $administrator): DeployedAccount => new DeployedAccount(
            Issuer::of($administrator['issuer']),
            Subject::of($administrator['subject']),
            AccountKind::PERSON,
            [RoleName::of(RoleName::ADMINISTRATOR)],
        ), $administrators);
        Assertion::true(\is_array($machineClients) && array_is_list($machineClients), 'archim_access.deployment.machine_clients is a list');
        foreach ($machineClients as $client) {
            $accounts[] = self::client($client);
        }

        return $accounts;
    }

    private static function client(mixed $client): DeployedAccount
    {
        Assertion::isArray($client, 'A machine client of the deployment is an object');
        $unknown = array_diff(array_keys($client), self::CLIENT_KEYS);
        Assertion::true($unknown === [], \sprintf('A machine client of the deployment has no %s; it has %s', implode(', ', $unknown), implode(', ', self::CLIENT_KEYS)));
        Assertion::string($client['issuer'] ?? null, 'A machine client of the deployment names its issuer');
        Assertion::string($client['subject'] ?? null, 'A machine client of the deployment names its subject');
        $roles = $client['roles'] ?? [];
        Assertion::true(\is_array($roles) && array_is_list($roles), 'The roles of a machine client of the deployment are a list');
        Assertion::allString($roles, 'The roles of a machine client of the deployment are named');
        $party = $client['party'] ?? null;
        Assertion::nullOrString($party, 'The party of a machine client of the deployment is its id');

        return new DeployedAccount(
            Issuer::of($client['issuer']),
            Subject::of($client['subject']),
            AccountKind::CLIENT,
            array_map(RoleName::of(...), $roles),
            $party === null ? null : PartyId::ofString($party),
        );
    }
}
