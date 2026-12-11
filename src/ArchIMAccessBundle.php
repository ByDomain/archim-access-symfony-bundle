<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle;

use ArchIM\Access\Infrastructure\AccessAssembly;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\PermissionCatalogueGateway;
use ArchIM\Access\TrustedIssuers;
use ArchIM\AccessSymfonyBundle\Deployment\AccessDeployment;
use ArchIM\AccessSymfonyBundle\Deployment\ConfiguredDeployment;
use ArchIM\AccessSymfonyBundle\Deployment\DeployCommand;
use ArchIM\AccessSymfonyBundle\Http\AccessRoutes;
use ArchIM\AccessSymfonyBundle\Http\AccountChangesController;
use ArchIM\AccessSymfonyBundle\Http\AccountsController;
use ArchIM\AccessSymfonyBundle\Http\Callers;
use ArchIM\AccessSymfonyBundle\Http\CataloguesController;
use ArchIM\AccessSymfonyBundle\Http\GrantsController;
use ArchIM\AccessSymfonyBundle\Http\InvitationsController;
use ArchIM\AccessSymfonyBundle\Http\MeController;
use ArchIM\AccessSymfonyBundle\Http\RegisteredAccounts;
use ArchIM\AccessSymfonyBundle\Http\RolesController;
use ArchIM\AccessSymfonyBundle\Security\InvalidAccessToken;
use ArchIM\Messaging\Republication\RepublishableHistory;
use ArchIM\RuntimeSymfonyBundle\ArchIMRuntimeBundle;
use ArchIM\RuntimeSymfonyBundle\Installation\Installations;
use Assert\Assertion;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;
use Enqueue\Dbal\DbalConnectionFactory;
use Interop\Queue\ConnectionFactory;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Access in a Symfony kernel (ADR 0024), from its assembly (`AccessAssembly`): its classes as services, each port with
 * Access's default or the service the application names, the issuers it trusts, its channels (`Ecotone\AccessContext`),
 * its migrations, its history to re-publish, its HTTP API, whose routes the application imports from
 * `@ArchIMAccessBundle/config/routes.php`, and the step of every deploy (`archim:access:deploy`): Access's catalogue
 * and, at its installation only, the first administrator and the machine clients the deployment needs from the
 * start. The access tokens of the API are validated by the application's firewall (`InvalidAccessToken` answers those
 * it refuses). The kernel's connection, service name, Distributed Bus and the
 * errors of the API as `application/problem+json` come from `ArchIMRuntimeBundle`.
 *
 * ```yaml
 * archim_access:
 *     trusted_issuers:               # each with whether its subjects are active at their first sign-in; values may
 *         - { issuer: '%env(ACCESS_ISSUER)%', activate_on_sign_in: false }   # come from the environment
 *     ports:                         # service id of a port => the application's service implementing it
 *         ArchIM\Access\ProviderDirectory\ProviderDirectories: App\Access\Directories
 *     deployment:                    # registered by archim:access:deploy when it installs Access, never after
 *         administrators:            # holding `administrator` everywhere
 *             - { issuer: '%env(ACCESS_ISSUER)%', subject: '%env(ACCESS_ADMINISTRATOR)%' }
 *         machine_clients: '%env(json:ACCESS_MACHINE_CLIENTS)%'   # or a list, each
 *             # { issuer: …, subject: …, roles: [ … ], party: … }, roles held everywhere, party optional
 * ```
 */
final class ArchIMAccessBundle extends AbstractBundle
{
    protected string $extensionAlias = 'archim_access';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('trusted_issuers')
                    ->info('The issuers whose subjects Access registers; none by default')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('issuer')->isRequired()->cannotBeEmpty()->end()
                            ->booleanNode('activate_on_sign_in')->defaultFalse()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ports')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('port')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('deployment')
                    ->info('The accounts archim:access:deploy registers, active, with their roles everywhere; none by default')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('administrators')
                            ->info('Holding the shipped administrator')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('issuer')->isRequired()->cannotBeEmpty()->end()
                                    ->scalarNode('subject')->isRequired()->cannotBeEmpty()->end()
                                ->end()
                            ->end()
                        ->end()
                        ->variableNode('machine_clients')
                            ->info('A list of { issuer, subject, roles, party }, or the environment variable holding it as JSON')
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('ecotone', ['namespaces' => [...new AccessAssembly()->namespaces(), 'ArchIM\AccessSymfonyBundle\Ecotone']]);
        $builder->prependExtensionConfig('archim_runtime', ['api_prefixes' => [AccessRoutes::PREFIX]]);
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => ['ArchIM\AccessSymfonyBundle\Migrations' => __DIR__ . '/Migrations']]);
        }
    }

    /** @param array{trusted_issuers: list<array{issuer: string, activate_on_sign_in: bool}>, ports: array<string, string>, deployment: array{administrators: list<array{issuer: string, subject: string}>, machine_clients: mixed}} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $assembly = new AccessAssembly();
        $ports = $assembly->ports();
        $unknown = array_diff(array_keys($config['ports']), array_keys($ports));
        Assertion::true($unknown === [], \sprintf('archim_access.ports: Access has no port %s; its ports are %s', implode(', ', $unknown), implode(', ', array_keys($ports))));
        Assertion::false(
            $config['trusted_issuers'] !== [] && isset($config['ports'][TrustedIssuers::class]),
            'archim_access: name the trusted issuers either in trusted_issuers or as a port, not both',
        );

        $services = $container->services();
        $services->defaults()
            ->autowire()
            ->bind(ConnectionFactory::class, new Reference(DbalConnectionFactory::class));
        $services->load('ArchIM\Access\\', \dirname(new \ReflectionClass(AccessAssembly::class)->getFileName() ?: '', 2) . '/');

        $services->set(AccessAssembly::class);
        foreach ($ports as $id => $interface) {
            if (isset($config['ports'][$id])) {
                $services->alias($id, $config['ports'][$id]);
                continue;
            }
            if ($id === TrustedIssuers::class && $config['trusted_issuers'] !== []) {
                $services->set($id, TrustedIssuers::class)
                    ->factory([ConfiguredIssuers::class, 'trusted'])
                    ->args([$config['trusted_issuers']]);
                continue;
            }
            $services->set($id, $interface)
                ->factory([new Reference(AccessAssembly::class), 'port'])
                ->args([$id, new Reference(DbalConnectionFactory::class)]);
        }
        $services->set('access.republishable_history', RepublishableHistory::class)
            ->factory([new Reference(AccessAssembly::class), 'republishableHistory'])
            ->tag(ArchIMRuntimeBundle::HISTORY_TAG);

        $services->set(AccessDeployment::class)
            ->factory([ConfiguredDeployment::class, 'deployment'])
            ->args([
                new Reference(PermissionCatalogueGateway::class),
                new Reference(AccountGateway::class),
                new Reference(Installations::class),
                new Reference(EcotoneClockInterface::class),
                $config['deployment']['administrators'],
                $config['deployment']['machine_clients'],
            ]);
        $services->set(DeployCommand::class)->tag('console.command');

        $services->set(InvalidAccessToken::class);
        $services->set(Callers::class);
        $services->set(RegisteredAccounts::class);
        foreach ([MeController::class, AccountsController::class, InvitationsController::class, AccountChangesController::class, GrantsController::class, RolesController::class, CataloguesController::class] as $controller) {
            $services->set($controller)->tag('controller.service_arguments');
        }
    }
}
