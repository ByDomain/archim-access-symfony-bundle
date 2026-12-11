<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Behat;

use ArchIM\Access\Infrastructure\ProviderDirectory\InMemoryProviderDirectory;
use ArchIM\Access\ProviderDirectory\ProviderDirectories;
use ArchIM\AccessSymfonyBundle\App\AccessKernel;
use ArchIM\Testing\Token\TestIssuer;
use FriendsOfBehat\SymfonyExtension\Bundle\FriendsOfBehatSymfonyExtensionBundle;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The kernel of the Behat scenarios, made by the Symfony extension for Behat: Access's test kernel on a database of
 * its own (`archim_access_behat`, or `BEHAT_DATABASE_DSN`), emptied before every scenario, with a fixed clock.
 */
final class BehatKernel extends AccessKernel
{
    public const string DATABASE = 'archim_access_behat';

    public const string DIRECTORIES = 'access.behat.provider_directories';

    /** An issuer Access trusts, with no provider directory: its subjects are registered, not invited. */
    public const string ISSUER_WITHOUT_DIRECTORY = 'https://plain.archim.test/realms/plain';

    /** The party the machine client `shop` of the deployment acts for. */
    public const string PARTY_OF_SHOP = '7d0f4a52-2c1e-4c8b-9a6e-5b3f1d2e8c41';

    public function __construct(string $environment = 'test', bool $debug = false)
    {
        parent::__construct(
            [
                'doctrine' => ['dbal' => ['url' => self::databaseOfScenarios()]],
                'archim_access' => [
                    'trusted_issuers' => [['issuer' => TestIssuer::DEFAULT_ISSUER], ['issuer' => self::ISSUER_WITHOUT_DIRECTORY]],
                    'ports' => [ProviderDirectories::class => self::DIRECTORIES],
                    // what archim:access:deploy registers, when a scenario deploys Access
                    'deployment' => [
                        'administrators' => [['issuer' => TestIssuer::DEFAULT_ISSUER, 'subject' => 'root']],
                        'machine_clients' => [
                            ['issuer' => TestIssuer::DEFAULT_ISSUER, 'subject' => 'erp', 'roles' => ['viewer']],
                            ['issuer' => TestIssuer::DEFAULT_ISSUER, 'subject' => 'shop', 'roles' => ['viewer'], 'party' => self::PARTY_OF_SHOP],
                        ],
                    ],
                ],
            ],
            [
                AccessApiContext::class => AccessApiContext::class,
                ClockInterface::class => FixedClock::class,
                'clock' => FixedClock::class,
                InMemoryProviderDirectory::class => InMemoryProviderDirectory::class,
            ],
        );
    }

    /** The test issuer's provider directory, in memory: the invitations it sent are read by the scenarios. */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->services()->set(self::DIRECTORIES, ProviderDirectories::class)
            ->factory([ProviderDirectories::class, 'configured'])
            ->args([[TestIssuer::DEFAULT_ISSUER => new Reference(InMemoryProviderDirectory::class)]]);
    }

    public static function databaseOfScenarios(): string
    {
        $dsn = getenv('BEHAT_DATABASE_DSN');
        if (\is_string($dsn) && $dsn !== '') {
            return $dsn;
        }

        return preg_replace('~/[^/?]+(\?|$)~', '/' . self::DATABASE . '$1', self::databaseDsn(), 1) ?? self::databaseDsn();
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();
        yield new FriendsOfBehatSymfonyExtensionBundle();
    }
}
