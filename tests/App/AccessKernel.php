<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\App;

use ArchIM\AccessSymfonyBundle\ArchIMAccessBundle;
use ArchIM\AccessSymfonyBundle\Http\AccessRoutes;
use ArchIM\AccessSymfonyBundle\Security\InvalidAccessToken;
use ArchIM\RuntimeSymfonyBundle\ArchIMRuntimeBundle;
use ArchIM\Testing\Kernel\InstalledPackagesRoot;
use ArchIM\Testing\Token\TestIssuer;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ecotone\SymfonyBundle\EcotoneSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * An application installing Access's bundle: the kernel of the bundle's tests, on the database of the integration
 * tests, with the firewall of Access's API validating the tokens of the test issuer
 * (`ArchIM\Testing\Token\TestIssuer`). Each test may add configuration and services of its own. Its routes are the
 * runtime's and Access's, imported as an application does.
 */
class AccessKernel extends Kernel
{
    use MicroKernelTrait;

    public const string AUDIENCE = 'archim-access';

    /** An issuer the firewall accepts tokens of, whose subjects Access does not register. */
    public const string UNTRUSTED_ISSUER = 'https://untrusted.archim.test/realms/other';

    /** Every kernel compiles its own container, so that the coverage of a bundle's wiring is each test's own. */
    private readonly string $instance;

    /**
     * @param array<string, array<string, mixed>> $config
     * @param array<string, class-string>         $services
     */
    public function __construct(private readonly array $config = [], private readonly array $services = [])
    {
        parent::__construct('test', false);
        $this->instance = bin2hex(random_bytes(8));
    }

    public static function databaseDsn(): string
    {
        $dsn = getenv('DATABASE_DSN');

        return \is_string($dsn) && $dsn !== '' ? $dsn : 'pgsql://archim:archim@localhost:55432/archim_test';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new DoctrineMigrationsBundle();
        yield new EcotoneSymfonyBundle();
        yield new ArchIMRuntimeBundle();
        yield new ArchIMAccessBundle();
    }

    public function getProjectDir(): string
    {
        return InstalledPackagesRoot::in(\dirname(__DIR__, 4) . '/vendor', $this->root(), [__NAMESPACE__ . '\\' => [__DIR__]]);
    }

    public function getCacheDir(): string
    {
        return $this->root() . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->root() . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $config = array_replace_recursive([
            'framework' => ['test' => true, 'secret' => 'test', 'http_method_override' => false],
            'doctrine' => ['dbal' => ['url' => self::databaseDsn(), 'server_version' => '18']],
            'doctrine_migrations' => [],
            'ecotone' => ['loadSrcNamespaces' => false, 'failFast' => false],
            'archim_runtime' => ['service_name' => 'access', 'amqp_dsn' => 'amqp://archim:archim@localhost:55672'],
            'archim_access' => ['trusted_issuers' => [['issuer' => TestIssuer::DEFAULT_ISSUER]]],
            // the firewall of Access's API, as an application configures it; the keys are the test issuer's, not found
            // by discovery
            'security' => ['firewalls' => ['access_api' => [
                'pattern' => '^' . AccessRoutes::PREFIX . '/',
                'stateless' => true,
                'access_token' => [
                    'token_handler' => ['oidc' => [
                        'audience' => self::AUDIENCE,
                        'issuers' => [TestIssuer::DEFAULT_ISSUER, self::UNTRUSTED_ISSUER],
                        'algorithms' => ['RS256'],
                        'keyset' => json_encode(new TestIssuer(new NativeClock())->keySet(), \JSON_THROW_ON_ERROR),
                    ]],
                    'failure_handler' => InvalidAccessToken::class,
                ],
            ]]],
        ], $this->config);
        foreach ($config as $extension => $values) {
            $container->extension($extension, $values);
        }
        $services = $container->services();
        // The clock the token's claims are checked against. FrameworkBundle 7.4 drops its own when symfony/clock is
        // installed for development only, as here, where security-bundle (which requires it) is a dev dependency;
        // an application requiring security-bundle has it.
        $services->set('clock', NativeClock::class);
        foreach ($this->services as $id => $class) {
            $services->set($id, $class)->autowire()->autoconfigure();
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@ArchIMRuntimeBundle/config/routes.php');
        $routes->import('@ArchIMAccessBundle/config/routes.php');
    }

    /**
     * One directory per run and kernel: no kernel boots a container compiled for another configuration or from the code
     * of an earlier run, and the coverage of the bundles' wiring is attributed to every test that boots a kernel, as
     * mutation testing needs. The run's directory is removed when it ends.
     */
    private function root(): string
    {
        static $run = null;
        if ($run === null) {
            $run = sys_get_temp_dir() . '/archim-access-symfony-bundle/' . getmypid() . '-' . bin2hex(random_bytes(4));
            register_shutdown_function(static function () use ($run): void {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($run, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach (is_dir($run) ? $files : [] as $file) {
                    $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                is_dir($run) && rmdir($run);
            });
        }

        return $run . '/' . $this->instance;
    }
}
