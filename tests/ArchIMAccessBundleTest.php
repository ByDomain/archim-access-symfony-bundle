<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle;

use ArchIM\Access\AccessReferences;
use ArchIM\Access\Infrastructure\PublicEvent\AccessHistory;
use ArchIM\Access\Infrastructure\ReadModel\DbalAccessReferences;
use ArchIM\Access\ProviderDirectory\ProviderDirectories;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\TrustedIssuers;
use ArchIM\AccessSymfonyBundle\App\AccessKernel;
use ArchIM\AccessSymfonyBundle\App\EveryPartyKnown;
use ArchIM\Messaging\Republication\RepublishableHistories;
use ArchIM\Testing\Kernel\ExceptionHandlers;
use ArchIM\Testing\Token\TestIssuer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;

/** Access's bundle in a kernel, without a database: what the container holds and what Ecotone was configured with. */
final class ArchIMAccessBundleTest extends TestCase
{
    private const string OTHER_ISSUER = 'https://id.example.com/realms/staff';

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
    public function access_reads_its_references_from_the_kernel_s_database_and_has_no_provider_directory_by_default(): void
    {
        $container = self::container(new AccessKernel());
        $directories = $container->get(ProviderDirectories::class);

        self::assertInstanceOf(DbalAccessReferences::class, $container->get(AccessReferences::class));
        self::assertInstanceOf(ProviderDirectories::class, $directories);
        self::assertNull($directories->directoryOf(Issuer::of(TestIssuer::DEFAULT_ISSUER)));
    }

    #[Test]
    public function access_trusts_the_issuers_its_configuration_names_and_activates_those_it_is_told_to(): void
    {
        $kernel = new AccessKernel(['archim_access' => ['trusted_issuers' => [['issuer' => TestIssuer::DEFAULT_ISSUER], ['issuer' => self::OTHER_ISSUER, 'activate_on_sign_in' => true]]]]);
        $trusted = self::container($kernel)->get(TrustedIssuers::class);

        self::assertInstanceOf(TrustedIssuers::class, $trusted);
        self::assertTrue($trusted->trusts(Issuer::of(TestIssuer::DEFAULT_ISSUER)), 'the test kernel\'s issuer');
        self::assertFalse($trusted->activatesAtOnce(Issuer::of(TestIssuer::DEFAULT_ISSUER)));
        self::assertTrue($trusted->trusts(Issuer::of(self::OTHER_ISSUER)));
        self::assertTrue($trusted->activatesAtOnce(Issuer::of(self::OTHER_ISSUER)));
        self::assertFalse($trusted->trusts(Issuer::of(AccessKernel::UNTRUSTED_ISSUER)));
    }

    /** The container of an image is compiled when the image is built; the issuers come from where it runs. */
    #[Test]
    public function a_trusted_issuer_comes_from_the_environment_the_kernel_runs_in(): void
    {
        $kernel = new AccessKernel(['archim_access' => ['trusted_issuers' => [['issuer' => '%env(ARCHIM_TEST_ISSUER)%', 'activate_on_sign_in' => '%env(bool:ARCHIM_TEST_ACTIVATE)%']]]]);
        $kernel->boot();
        $_SERVER['ARCHIM_TEST_ISSUER'] = self::OTHER_ISSUER;
        $_SERVER['ARCHIM_TEST_ACTIVATE'] = 'true';
        try {
            $trusted = $kernel->getContainer()->get('test.service_container')->get(TrustedIssuers::class);
        } finally {
            unset($_SERVER['ARCHIM_TEST_ISSUER'], $_SERVER['ARCHIM_TEST_ACTIVATE']);
        }

        self::assertInstanceOf(TrustedIssuers::class, $trusted);
        self::assertTrue($trusted->trusts(Issuer::of(self::OTHER_ISSUER)));
        self::assertTrue($trusted->activatesAtOnce(Issuer::of(self::OTHER_ISSUER)));
        self::assertFalse($trusted->trusts(Issuer::of(TestIssuer::DEFAULT_ISSUER)), 'the issuers configured replace the test kernel\'s');
    }

    #[Test]
    public function without_trusted_issuers_access_trusts_none(): void
    {
        $kernel = new AccessKernel(['archim_access' => ['trusted_issuers' => null]]);
        $trusted = self::container($kernel)->get(TrustedIssuers::class);

        self::assertInstanceOf(TrustedIssuers::class, $trusted);
        self::assertFalse($trusted->trusts(Issuer::of(TestIssuer::DEFAULT_ISSUER)));
    }

    #[Test]
    public function the_application_names_its_own_implementation_of_a_port(): void
    {
        $kernel = new AccessKernel(
            ['archim_access' => ['ports' => [AccessReferences::class => 'app.references']]],
            ['app.references' => EveryPartyKnown::class],
        );

        self::assertInstanceOf(EveryPartyKnown::class, self::container($kernel)->get(AccessReferences::class));
    }

    #[Test]
    public function the_trusted_issuers_are_named_once(): void
    {
        $this->expectExceptionMessage('archim_access: name the trusted issuers either in trusted_issuers or as a port, not both');

        new AccessKernel(['archim_access' => ['ports' => [TrustedIssuers::class => 'app.trusted_issuers']]])->boot();
    }

    #[Test]
    public function a_port_access_does_not_have_is_refused(): void
    {
        $this->expectExceptionMessage(\sprintf(
            'archim_access.ports: Access has no port %s; its ports are %s, %s, %s',
            Issuer::class,
            AccessReferences::class,
            TrustedIssuers::class,
            ProviderDirectories::class,
        ));

        new AccessKernel(['archim_access' => ['ports' => [Issuer::class => 'app.issuer']]])->boot();
    }

    #[Test]
    public function the_kernel_re_publishes_access_s_history(): void
    {
        $histories = self::container(new AccessKernel())->get(RepublishableHistories::class);

        self::assertInstanceOf(RepublishableHistories::class, $histories);
        self::assertSame(AccessHistory::republishable()->publicNames, $histories->publicNames());
    }

    #[Test]
    public function ecotone_runs_access_s_channels(): void
    {
        $kernel = new AccessKernel();
        $kernel->boot();
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        self::assertSame(0, $application->run(new ArrayInput(['command' => 'ecotone:list']), $output));
        $consumers = $output->fetch();
        self::assertStringContainsString('access.party_events', $consumers);
        self::assertStringContainsString('access.provider_directory', $consumers);
    }

    #[Test]
    public function access_s_api_answers_a_request_without_a_token_as_a_problem(): void
    {
        $kernel = new AccessKernel();
        $kernel->boot();

        $response = $kernel->handle(Request::create('/access/v1/me'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401], json_decode((string) $response->getContent(), true));
    }

    private static function container(AccessKernel $kernel): ContainerInterface
    {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }
}
