<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle;

use ArchIM\Access\Infrastructure\Party\KnownParties;
use ArchIM\Access\Infrastructure\ReadModel\AccountsProjection;
use ArchIM\Access\Infrastructure\ReadModel\CataloguesProjection;
use ArchIM\Access\Infrastructure\ReadModel\RolesProjection;
use ArchIM\AccessSymfonyBundle\App\AccessKernel;
use ArchIM\Messaging\Outbox\OutboxConfig;
use ArchIM\Testing\Kernel\ExceptionHandlers;
use ArchIM\Testing\Token\TestIssuer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;

/** Access's bundle in a kernel on PostgreSQL: its migrations, and a subject signing in through the firewall. */
#[Group('integration')]
final class AccessBundleIntegrationTest extends TestCase
{
    private ExceptionHandlers $exceptionHandlers;

    protected function setUp(): void
    {
        $this->exceptionHandlers = ExceptionHandlers::snapshot();
    }

    protected function tearDown(): void
    {
        $this->exceptionHandlers->restore();
    }

    #[Test]
    public function a_subject_signing_in_is_registered_projected_and_published(): void
    {
        $kernel = new AccessKernel();
        $kernel->boot();
        $this->console($kernel, ['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $this->console($kernel, ['command' => 'ecotone:migration:database:setup', '--initialize' => true]);
        $connection = self::connection($kernel);
        $outbox = (int) $connection->fetchOne('SELECT count(*) FROM enqueue WHERE queue = ?', [OutboxConfig::CHANNEL]);
        $subject = 'subject-' . bin2hex(random_bytes(6));
        $token = new TestIssuer(new NativeClock())->accessToken($subject, AccessKernel::AUDIENCE);

        $response = $kernel->handle(Request::create('/access/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('awaiting_activation', $connection->fetchOne('SELECT status FROM ' . AccountsProjection::ACCOUNTS . ' WHERE subject = ?', [$subject]), 'projected');
        self::assertSame($outbox + 1, (int) $connection->fetchOne('SELECT count(*) FROM enqueue WHERE queue = ?', [OutboxConfig::CHANNEL]), 'published');
    }

    /**
     * On a database of its own: dropping Access's tables where the other tests run would leave their event streams
     * without the read models built from them (the shipped roles, defined once, would no longer be found).
     */
    #[Test]
    public function the_migrations_create_access_s_tables_where_they_have_not_run(): void
    {
        $database = self::databaseOfItsOwn();
        $kernel = new AccessKernel(['doctrine' => ['dbal' => ['url' => $database]]]);
        $kernel->boot();
        $connection = self::connection($kernel);
        $this->console($kernel, ['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $tables = [AccountsProjection::GRANTS, AccountsProjection::ACCOUNTS, RolesProjection::PERMISSIONS, RolesProjection::ROLES, CataloguesProjection::PERMISSIONS, CataloguesProjection::CATALOGUES, KnownParties::TABLE];
        $connection->executeStatement('DROP TABLE IF EXISTS ' . implode(', ', $tables) . ' CASCADE');
        $connection->executeStatement("DELETE FROM doctrine_migration_versions WHERE version LIKE 'ArchIM%AccessSymfonyBundle%'");

        // a later deployment: another process, so another kernel; Doctrine freezes a migration once it has run
        $this->console(new AccessKernel(['doctrine' => ['dbal' => ['url' => $database]]]), ['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);

        foreach ($tables as $table) {
            self::assertNotNull($connection->fetchOne('SELECT to_regclass(?)', [$table]), $table);
        }
    }

    /** `archim_access_migrations` next to the integration tests' database, created when missing. */
    private static function databaseOfItsOwn(): string
    {
        $dsn = preg_replace('~/[^/?]+(\?|$)~', '/archim_access_migrations$1', AccessKernel::databaseDsn(), 1) ?? AccessKernel::databaseDsn();
        $server = DriverManager::getConnection(['dbname' => 'postgres'] + new DsnParser(['pgsql' => 'pdo_pgsql'])->parse(AccessKernel::databaseDsn()));
        if ($server->fetchOne("SELECT 1 FROM pg_database WHERE datname = 'archim_access_migrations'") === false) {
            $server->executeStatement('CREATE DATABASE archim_access_migrations');
        }
        $server->close();

        return $dsn;
    }

    private static function connection(AccessKernel $kernel): Connection
    {
        $connection = $kernel->getContainer()->get('test.service_container')->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /** @param array<string, mixed> $input */
    private function console(AccessKernel $kernel, array $input): void
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        self::assertSame(0, $application->run(new ArrayInput($input), $output), $output->fetch());
    }
}
