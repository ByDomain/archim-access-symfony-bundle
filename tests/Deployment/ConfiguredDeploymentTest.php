<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\PartyId;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\PublishedLanguage\Subject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConfiguredDeploymentTest extends TestCase
{
    private const string ISSUER = 'https://id.example.com/realms/archim';

    private const string PARTY = '7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41';

    #[Test]
    public function the_administrators_hold_the_administrator_and_the_machine_clients_their_roles(): void
    {
        $accounts = ConfiguredDeployment::accounts(
            [['issuer' => self::ISSUER, 'subject' => 'root']],
            [
                ['issuer' => self::ISSUER, 'subject' => 'erp', 'roles' => ['viewer', 'editor']],
                ['issuer' => self::ISSUER, 'subject' => 'shop', 'party' => self::PARTY],
            ],
        );

        self::assertEquals([
            new DeployedAccount(Issuer::of(self::ISSUER), Subject::of('root'), AccountKind::PERSON, [RoleName::of('administrator')]),
            new DeployedAccount(Issuer::of(self::ISSUER), Subject::of('erp'), AccountKind::CLIENT, [RoleName::of('viewer'), RoleName::of('editor')]),
            new DeployedAccount(Issuer::of(self::ISSUER), Subject::of('shop'), AccountKind::CLIENT, [], PartyId::ofString(self::PARTY)),
        ], $accounts);
    }

    /** As an application gives them from the environment: `%env(json:ACCESS_MACHINE_CLIENTS)%`. */
    #[Test]
    public function the_machine_clients_may_be_none(): void
    {
        self::assertSame([], ConfiguredDeployment::accounts([], []));
        self::assertSame([], ConfiguredDeployment::accounts([], json_decode('[]', true)));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function malformed(): iterable
    {
        yield 'not a list' => [['erp' => ['issuer' => self::ISSUER, 'subject' => 'erp']], 'archim_access.deployment.machine_clients is a list'];
        yield 'a string' => ['erp', 'archim_access.deployment.machine_clients is a list'];
        yield 'a client not an object' => [['erp'], 'A machine client of the deployment is an object'];
        yield 'an unknown key' => [[['issuer' => self::ISSUER, 'subject' => 'erp', 'role' => 'viewer']], 'A machine client of the deployment has no role; it has issuer, subject, roles, party'];
        yield 'no issuer' => [[['subject' => 'erp']], 'A machine client of the deployment names its issuer'];
        yield 'no subject' => [[['issuer' => self::ISSUER]], 'A machine client of the deployment names its subject'];
        yield 'roles not a list' => [[['issuer' => self::ISSUER, 'subject' => 'erp', 'roles' => 'viewer']], 'The roles of a machine client of the deployment are a list'];
        yield 'a role not named' => [[['issuer' => self::ISSUER, 'subject' => 'erp', 'roles' => [1]]], 'The roles of a machine client of the deployment are named'];
        yield 'a party not an id' => [[['issuer' => self::ISSUER, 'subject' => 'erp', 'party' => 7]], 'The party of a machine client of the deployment is its id'];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function malformed_machine_clients_are_refused(mixed $machineClients, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        ConfiguredDeployment::accounts([], $machineClients);
    }

    #[Test]
    public function an_administrator_without_a_subject_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ConfiguredDeployment::accounts([['issuer' => self::ISSUER, 'subject' => '']], []);
    }
}
