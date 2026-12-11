<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\Command\GrantRole;
use ArchIM\Access\PublishedLanguage\Command\RegisterAccount;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\PermissionCatalogueGateway;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\AccessSymfonyBundle\App\AccessKernel;
use ArchIM\RuntimeSymfonyBundle\Installation\Installations;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ecotone\Messaging\Scheduling\DatePoint;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The installation of Access, with Access's gateways recording what they are asked and the runtime's installations on
 * PostgreSQL, in a transaction rolled back after each test. The deploy on a whole kernel is the Behat scenarios'.
 */
#[Group('integration')]
final class AccessDeploymentIntegrationTest extends TestCase
{
    private const string ISSUER = 'https://id.example.com/realms/archim';

    private Connection $connection;

    /** @var list<object> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(new DsnParser(['pgsql' => 'pdo_pgsql'])->parse(AccessKernel::databaseDsn()));
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . Installations::TABLE);
        $this->connection->executeStatement(Installations::SCHEMA);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->connection->close();
    }

    /** As a kernel configuring machine clients only: they are registered, and Access waits for its administrator. */
    #[Test]
    public function access_without_a_first_administrator_is_not_installed(): void
    {
        $erp = new DeployedAccount(Issuer::of(self::ISSUER), Subject::of('erp'), AccountKind::CLIENT, [RoleName::of('viewer')]);

        $deployed = $this->deployment($erp)->deploy();

        self::assertSame([AccessDeployment::NO_ADMINISTRATOR], $deployed->refused);
        self::assertNull(new Installations($this->connection)->installedAt('access'));
        self::assertSame(['catalogue', RegisterAccount::class, GrantRole::class], array_map(static fn(object $sent): string => $sent instanceof \stdClass ? 'catalogue' : $sent::class, $this->sent));
        self::assertSame([AccessDeployment::NO_ADMINISTRATOR], $this->deployment()->deploy()->refused, 'nor with no account at all');
    }

    #[Test]
    public function access_is_installed_with_its_first_administrator(): void
    {
        $root = new DeployedAccount(Issuer::of(self::ISSUER), Subject::of('root'), AccountKind::PERSON, [RoleName::of(RoleName::ADMINISTRATOR)]);

        $deployed = $this->deployment($root)->deploy();

        self::assertSame([], $deployed->refused);
        self::assertSame(1, $deployed->accounts);
        self::assertEquals(new \DateTimeImmutable('2026-12-11T09:00:00+00:00'), new Installations($this->connection)->installedAt('access'));
    }

    private function deployment(DeployedAccount ...$accounts): AccessDeployment
    {
        $sent = &$this->sent;
        $catalogues = $this->createStub(PermissionCatalogueGateway::class);
        $catalogues->method('replace')->willReturnCallback(static function () use (&$sent): void {
            $sent[] = new \stdClass();
        });
        $gateway = $this->createStub(AccountGateway::class);
        $gateway->method('register')->willReturnCallback(static function (RegisterAccount $command) use (&$sent): void {
            $sent[] = $command;
        });
        $gateway->method('grant')->willReturnCallback(static function (GrantRole $command) use (&$sent): void {
            $sent[] = $command;
        });
        $clock = $this->createStub(EcotoneClockInterface::class);
        $clock->method('now')->willReturn(new DatePoint('2026-12-11T09:00:00+00:00'));

        return new AccessDeployment($catalogues, $gateway, new Installations($this->connection), $clock, array_values($accounts));
    }
}
