<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Behat;

use ArchIM\Access\Account;
use ArchIM\Access\Infrastructure\Party\KnownParties;
use ArchIM\Access\Infrastructure\ProviderDirectory\InMemoryProviderDirectory;
use ArchIM\Access\Infrastructure\ReadModel\AccountsProjection;
use ArchIM\Access\Infrastructure\ReadModel\CataloguesProjection;
use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\AccountKind;
use ArchIM\Access\PublishedLanguage\CataloguedPermission;
use ArchIM\Access\PublishedLanguage\Command\DefineRole;
use ArchIM\Access\PublishedLanguage\Command\GrantRole;
use ArchIM\Access\PublishedLanguage\Command\RegisterAccount;
use ArchIM\Access\PublishedLanguage\Command\ReplacePermissionCatalogue;
use ArchIM\Access\PublishedLanguage\Command\SuspendAccount;
use ArchIM\Access\PublishedLanguage\Grant;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\ModuleName;
use ArchIM\Access\PublishedLanguage\Permission;
use ArchIM\Access\PublishedLanguage\PermissionCatalogueGateway;
use ArchIM\Access\PublishedLanguage\ResourceKind;
use ArchIM\Access\PublishedLanguage\RoleGateway;
use ArchIM\Access\PublishedLanguage\RoleName;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\AccessSymfonyBundle\App\AccessKernel;
use ArchIM\Contract\Access\AccessContract;
use ArchIM\RuntimeSymfonyBundle\Installation\Installations;
use ArchIM\Testing\Token\TestIssuer;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\PathFinder;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Assert;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Access's HTTP API through the kernel, without a server, with access tokens signed by the test issuer
 * (`TestIssuer`), whose keys the test kernel's firewall trusts. Every response is checked against Access's OpenAPI
 * definition, and so is every request Access accepted (a `2xx`). `{account of <subject>}` in a path, a body or an
 * expected answer stands for the id of the account of that subject at the test issuer, and `{account at the issuer
 * without a directory of <subject>}` for its account at the other issuer the kernel trusts.
 */
final class AccessApiContext implements Context
{
    private static bool $databaseExists = false;

    private ?Response $response = null;

    private ?int $deployExitCode = null;

    private string $deployOutput = '';

    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly Connection $connection,
        private readonly AccountGateway $accounts,
        private readonly PermissionCatalogueGateway $catalogues,
        private readonly RoleGateway $roles,
        private readonly InMemoryProviderDirectory $directory,
        private readonly Installations $installations,
    ) {}

    /** Every scenario starts on an empty database with Access's tables and the kernel's Ecotone tables. */
    #[BeforeScenario]
    public function emptyDatabase(): void
    {
        $this->createDatabase();
        $this->connection->executeStatement('DROP SCHEMA public CASCADE');
        $this->connection->executeStatement('CREATE SCHEMA public');
        $this->console(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $this->console(['command' => 'ecotone:migration:database:setup', '--initialize' => true]);
    }

    /** As Access's app does at every deploy: the shipped administrator role then holds Access's permissions. */
    private function catalogued(): void
    {
        $this->catalogues->replace(AccessPermissions::catalogue(self::now()));
    }

    /**
     * Access's catalogue, and a module's that gives the shipped roles their permissions, as the apps send them at
     * every deploy: a role is defined once a catalogue names it as a default. The administrator holds every one, so
     * that it may grant every role (an account grants only what it holds).
     */
    #[Given('the permissions are catalogued')]
    public function everyCatalogue(): void
    {
        $this->catalogued();
        $this->catalogues->replace(new ReplacePermissionCatalogue(ModuleName::of('catalog'), [
            new CataloguedPermission(Permission::of('catalog.view'), 'View the catalogue', [RoleName::of(RoleName::VIEWER), RoleName::of(RoleName::EDITOR), RoleName::of(RoleName::ADMINISTRATOR)]),
            new CataloguedPermission(Permission::of('catalog.edit'), 'Edit the catalogue', [RoleName::of(RoleName::EDITOR), RoleName::of(RoleName::ADMINISTRATOR)], [ResourceKind::of('channel')]),
        ], self::now()));
    }

    #[Given('the role :role holds :permission')]
    public function roleHolding(string $role, string $permission): void
    {
        $this->roles->define(new DefineRole(RoleName::of($role), [Permission::of($permission)], self::now()));
    }

    #[Given(':subject has an active account')]
    public function activeAccount(string $subject): void
    {
        $this->accounts->register(new RegisterAccount(self::issuerOf(), Subject::of($subject), AccountKind::PERSON, self::now()));
    }

    #[Given(':subject has an active account holding the role :role')]
    public function activeAccountHolding(string $subject, string $role): void
    {
        $this->activeAccount($subject);
        $this->accounts->grant(new GrantRole(AccountId::ofString(self::accountOf($subject)), Grant::everywhere(RoleName::of($role)), self::now()));
    }

    #[Given(':subject has a suspended account holding the role :role')]
    public function suspendedAccountHolding(string $subject, string $role): void
    {
        $this->activeAccountHolding($subject, $role);
        $this->accounts->suspend(new SuspendAccount(AccountId::ofString(self::accountOf($subject)), self::now()));
    }

    #[Given(':subject has a machine client account')]
    public function machineClient(string $subject): void
    {
        $this->accounts->register(new RegisterAccount(self::issuerOf(), Subject::of($subject), AccountKind::CLIENT, self::now()));
    }

    /** As if Party's public event of its registration had arrived. */
    #[Given('Access knows the party :partyId')]
    public function knownParty(string $partyId): void
    {
        $this->connection->insert(KnownParties::TABLE, ['party_id' => $partyId, 'kind' => 'person', 'version' => 1, 'registered_at' => '2026-11-30 10:00:00+00']);
    }

    #[When('I send a :method request to :path')]
    public function sendWithoutToken(string $method, string $path): void
    {
        $this->send($method, $path, null);
    }

    #[When(':subject sends a :method request to :path')]
    public function sendAsSubject(string $subject, string $method, string $path): void
    {
        $this->send($method, $path, $this->issuer()->accessToken($subject, AccessKernel::AUDIENCE));
    }

    #[When(':subject sends a :method request to :path with:')]
    public function sendAsSubjectWith(string $subject, string $method, string $path, PyStringNode $body): void
    {
        $this->send($method, $path, $this->issuer()->accessToken($subject, AccessKernel::AUDIENCE), $this->withAccounts($body->getRaw()));
    }

    /** The test issuer's key, but an issuer the firewall accepts and Access does not trust. */
    #[When(':subject of the untrusted issuer sends a :method request to :path')]
    public function sendAsUntrustedSubject(string $subject, string $method, string $path): void
    {
        $this->send($method, $path, new TestIssuer(new FixedClock(), AccessKernel::UNTRUSTED_ISSUER)->accessToken($subject, AccessKernel::AUDIENCE));
    }

    #[When(':subject sends a :method request to :path with a token for :audience')]
    public function sendForAudience(string $subject, string $method, string $path, string $audience): void
    {
        $this->send($method, $path, $this->issuer()->accessToken($subject, $audience));
    }

    #[When(':subject sends a :method request to :path with an expired token')]
    public function sendExpired(string $subject, string $method, string $path): void
    {
        $this->send($method, $path, $this->issuer()->accessToken($subject, AccessKernel::AUDIENCE, lifetime: -60));
    }

    #[When(':subject sends a :method request to :path with a token of another key')]
    public function sendWithAnotherKey(string $subject, string $method, string $path): void
    {
        $this->send($method, $path, $this->issuer()->forgedAccessToken($subject, AccessKernel::AUDIENCE));
    }

    #[When('I send a :method request to :path with the token :token')]
    public function sendWithToken(string $method, string $path, string $token): void
    {
        $this->send($method, $path, $token);
    }

    #[Then('the response status is :status')]
    public function theStatusIs(int $status): void
    {
        Assert::assertSame($status, $this->response()->getStatusCode(), (string) $this->response()->getContent());
    }

    #[Then('the response header :header is :value')]
    public function theHeaderIs(string $header, string $value): void
    {
        Assert::assertSame($this->withAccounts($value), $this->response()->headers->get($header));
    }

    #[Then('the response field :field is :value')]
    public function theFieldIs(string $field, string $value): void
    {
        Assert::assertSame(self::json('{"value": ' . $this->withAccounts($value) . '}')['value'], $this->body()[$field] ?? null, (string) $this->response()->getContent());
    }

    #[Then('the response field :field is:')]
    public function theFieldIsLong(string $field, PyStringNode $value): void
    {
        $this->theFieldIs($field, $value->getRaw());
    }

    #[When('Access is deployed')]
    public function deployed(): void
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $this->deployExitCode = $application->run(new ArrayInput(['command' => 'archim:access:deploy']), $output);
        $this->deployOutput = $output->fetch();
    }

    /** The deploy installed Access with the accounts of the configuration. */
    #[Then('the deploy succeeds')]
    public function deploySucceeded(): void
    {
        $this->assertDeployEnded(0);
        Assert::assertStringContainsString('Access is installed with the 3 accounts of the configuration', $this->deployOutput);
    }

    #[Then('the deploy succeeds, Access being installed already')]
    public function deploySucceededInstalled(): void
    {
        $this->assertDeployEnded(0);
        Assert::assertStringContainsString('the accounts of the configuration are left to the administrators', $this->deployOutput);
    }

    /** Every catalogue of the scenarios, as the apps sent them at an earlier deploy. */
    #[Given('the catalogues were published at :moment')]
    public function cataloguedAt(string $moment): void
    {
        $this->catalogues->replace(AccessPermissions::catalogue(new \DateTimeImmutable($moment)));
    }

    #[Then('Access\'s catalogue was published at :moment')]
    public function accessCataloguePublishedAt(string $moment): void
    {
        $at = $this->connection->fetchOne('SELECT published_at FROM ' . CataloguesProjection::CATALOGUES . ' WHERE module = ?', [AccessPermissions::MODULE]);
        Assert::assertIsString($at);
        Assert::assertEquals(new \DateTimeImmutable($moment), new \DateTimeImmutable($at));
    }

    /** As an earlier deploy of this database left it, whatever accounts it registered then. */
    #[Given('Access was installed before')]
    public function installedBefore(): void
    {
        $this->installations->installed(AccessPermissions::MODULE, new \DateTimeImmutable('2026-11-30T10:00:00+00:00'));
    }

    /** The deploy fails, naming each refusal, one per line. */
    #[Then('the deploy fails, refusing:')]
    public function deployFailed(PyStringNode $refusals): void
    {
        $this->assertDeployEnded(1);
        $refused = array_values(array_map(static fn(string $line): string => substr($line, \strlen('Refused: ')), array_filter(explode("\n", $this->deployOutput), static fn(string $line): bool => str_starts_with($line, 'Refused: '))));
        Assert::assertSame(array_map($this->withAccounts(...), $refusals->getStrings()), $refused);
    }

    /** With what the command wrote, which a failed assertion of PHPUnit cannot show under Behat. */
    private function assertDeployEnded(int $exitCode): void
    {
        if ($this->deployExitCode !== $exitCode) {
            throw new \RuntimeException(\sprintf("The deploy ended with %s, not %d:\n%s", var_export($this->deployExitCode, true), $exitCode, $this->deployOutput));
        }
    }

    /** The account of the subject, at the test issuer: its kind, status, party and the roles it holds everywhere. */
    #[Then('the account of :subject is an active :kind holding :roles')]
    public function accountHolding(string $subject, string $kind, string $roles): void
    {
        $account = $this->connection->fetchAssociative('SELECT kind, status FROM ' . AccountsProjection::ACCOUNTS . ' WHERE account_id = ?', [self::accountOf($subject)]);
        Assert::assertSame(['kind' => $kind, 'status' => 'active'], $account);
        Assert::assertSame(
            $roles === 'no role' ? [] : array_map(trim(...), explode(',', $roles)),
            $this->connection->fetchFirstColumn('SELECT role FROM ' . AccountsProjection::GRANTS . " WHERE account_id = ? AND resource_kind = '' ORDER BY role", [self::accountOf($subject)]),
        );
    }

    #[Then('the account of :subject acts for the party :partyId')]
    public function actsFor(string $subject, string $partyId): void
    {
        Assert::assertSame($partyId, $this->connection->fetchOne('SELECT party_id FROM ' . AccountsProjection::ACCOUNTS . ' WHERE account_id = ?', [self::accountOf($subject)]));
    }

    #[Then('the accounts Access holds are :count')]
    public function accountsHeld(int $count): void
    {
        Assert::assertSame($count, (int) $this->connection->fetchOne('SELECT count(*) FROM ' . AccountsProjection::ACCOUNTS));
    }

    /** The accounts answered, by their subjects, in their order. */
    #[Then('the accounts answered are those of :subjects')]
    public function theAccountsAre(string $subjects): void
    {
        $accounts = $this->body()['accounts'] ?? null;
        Assert::assertIsArray($accounts);
        Assert::assertSame(
            $subjects === 'nobody' ? [] : array_map(trim(...), explode(',', $subjects)),
            array_map(static fn(mixed $account): mixed => \is_array($account) ? $account['subject'] ?? null : null, $accounts),
        );
    }

    #[Then('the catalogues answered are of :modules')]
    public function theCataloguesAre(string $modules): void
    {
        $catalogues = $this->body()['catalogues'] ?? null;
        Assert::assertIsArray($catalogues);
        Assert::assertSame(array_map(trim(...), explode(',', $modules)), array_map(static fn(mixed $catalogue): mixed => \is_array($catalogue) ? $catalogue['module'] ?? null : null, $catalogues));
    }

    /** The member of a list answered whose `module` is the one named, compared whole. */
    #[Then('the response field :field holds, for :module:')]
    public function theListHolds(string $field, string $module, PyStringNode $expected): void
    {
        $list = $this->body()[$field] ?? null;
        Assert::assertIsArray($list);
        Assert::assertEquals(self::json($expected->getRaw()), array_find($list, static fn(mixed $member): bool => \is_array($member) && ($member['module'] ?? null) === $module));
    }

    #[Then('the invitations sent are to :emails')]
    public function theInvitationsAre(string $emails): void
    {
        Assert::assertSame($emails === 'nobody' ? [] : array_map(trim(...), explode(',', $emails)), $this->directory->invitationsSent);
    }

    #[Then('the last event Access recorded for the account of :subject is :event')]
    public function lastEvent(string $subject, string $event): void
    {
        $table = $this->connection->fetchOne('SELECT stream_name FROM event_streams WHERE real_stream_name = ?', [Account::STREAM]);
        Assert::assertIsString($table);
        Assert::assertSame($event, $this->connection->fetchOne(\sprintf('SELECT event_name FROM %s WHERE metadata->>\'_aggregate_id\' = ? ORDER BY no DESC LIMIT 1', self::identifier($table)), [self::accountOf($subject)]));
    }

    /** The whole body, as JSON: objects compared whatever the order of their members, lists in their order. */
    #[Then('the response body is:')]
    public function theBodyIs(PyStringNode $expected): void
    {
        Assert::assertEquals(self::json($this->withAccounts($expected->getRaw())), $this->body(), (string) $this->response()->getContent());
    }

    #[Then('the response is a :status :type problem')]
    public function theResponseIsAProblem(int $status, string $type): void
    {
        $this->theStatusIs($status);
        Assert::assertSame('application/problem+json', $this->response()->headers->get('Content-Type'));
        $problem = $this->body();
        Assert::assertSame($type === 'about:blank' ? $type : 'https://archim.bydomain/problem/' . $type, $problem['type'] ?? null);
        Assert::assertSame($status, $problem['status'] ?? null);
        if ($type === 'about:blank') {
            Assert::assertArrayNotHasKey('detail', $problem, 'a problem of authentication or authorisation tells nothing more');
        }
    }

    #[Then('Access recorded :count events for the account of :subject')]
    public function accountRecorded(int $count, string $subject): void
    {
        $table = $this->connection->fetchOne('SELECT stream_name FROM event_streams WHERE real_stream_name = ?', [Account::STREAM]);
        $recorded = $table === false ? 0 : (int) $this->connection->fetchOne(\sprintf('SELECT count(*) FROM %s WHERE metadata->>\'_aggregate_id\' = ?', self::identifier((string) $table)), [self::accountOf($subject)]);

        Assert::assertSame($count, $recorded);
    }

    #[Then('the account of :subject does not hold the role :role')]
    public function doesNotHold(string $subject, string $role): void
    {
        Assert::assertFalse($this->connection->fetchOne('SELECT 1 FROM ' . AccountsProjection::GRANTS . ' WHERE account_id = ? AND role = ?', [self::accountOf($subject), $role]));
    }

    #[Then('Access holds no account')]
    public function noAccount(): void
    {
        Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM ' . AccountsProjection::ACCOUNTS));
    }

    private function send(string $method, string $path, ?string $token, ?string $body = null): void
    {
        $server = ['HTTP_ACCEPT' => 'application/json']
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token])
            + ($body === null ? [] : ['CONTENT_TYPE' => 'application/json']);
        $request = Request::create($this->withAccounts($path), $method, server: $server, content: $body);
        $this->response = $this->kernel->handle($request);
        $this->checkAgainstDefinition($request, $this->response);
    }

    private function issuer(): TestIssuer
    {
        return new TestIssuer(new FixedClock());
    }

    private static function accountOf(string $subject): string
    {
        return (string) AccountId::of(self::issuerOf(), Subject::of($subject));
    }

    private static function now(): \DateTimeImmutable
    {
        return new FixedClock()->now();
    }

    private static function issuerOf(): Issuer
    {
        return Issuer::of(TestIssuer::DEFAULT_ISSUER);
    }

    private function withAccounts(string $text): string
    {
        $text = preg_replace_callback(
            '/\{account at the issuer without a directory of ([^{}"]+)\}/',
            static fn(array $match): string => (string) AccountId::of(Issuer::of(BehatKernel::ISSUER_WITHOUT_DIRECTORY), Subject::of($match[1])),
            $text,
        ) ?? $text;

        return preg_replace_callback('/\{account of ([^{}"]+)\}/', static fn(array $match): string => self::accountOf($match[1]), $text) ?? $text;
    }

    private function response(): Response
    {
        return $this->response ?? throw new \LogicException('No request was sent');
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return self::json((string) $this->response()->getContent());
    }

    /** A PostgreSQL identifier, quoted as every DBAL 4 release can (`quoteSingleIdentifier()` came only with 4.3). */
    private static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** @return array<string, mixed> */
    private static function json(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function checkAgainstDefinition(Request $request, Response $response): void
    {
        $validator = new ValidatorBuilder()->fromYamlFile((string) realpath(AccessContract::OPENAPI));
        $psr = new PsrHttpFactory(new Psr17Factory(), new Psr17Factory(), new Psr17Factory(), new Psr17Factory());
        $psrRequest = $psr->createRequest($request);
        try {
            $operation = $response->isSuccessful()
                ? $validator->getServerRequestValidator()->validate($psrRequest)
                : $this->operation($validator->getServerRequestValidator()->getSchema(), $request, $response);
            if ($operation !== null) {
                $validator->getResponseValidator()->validate($operation, $psr->createResponse($response));
            }
        } catch (ValidationFailed $failure) {
            $reasons = [];
            for ($error = $failure; $error !== null; $error = $error->getPrevious()) {
                $reasons[] = $error->getMessage();
            }
            Assert::fail(\sprintf("%s %s does not follow Access's OpenAPI definition:\n%s\n%s", $request->getMethod(), $request->getRequestUri(), implode("\n", $reasons), (string) $response->getContent()));
        }
    }

    /** `null` for a request to no operation of the definition, which can only be answered `404` or `405`. */
    private function operation(\cebe\openapi\spec\OpenApi $definition, Request $request, Response $response): ?OperationAddress
    {
        $operations = new PathFinder($definition, $request->getPathInfo(), $request->getMethod())->search();
        if ($operations === [] && \in_array($response->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED], true)) {
            return null;
        }
        Assert::assertCount(1, $operations, \sprintf("%s %s is not in Access's OpenAPI definition", $request->getMethod(), $request->getPathInfo()));

        return $operations[0];
    }

    private function createDatabase(): void
    {
        if (self::$databaseExists) {
            return;
        }
        $params = $this->connection->getParams();
        $server = DriverManager::getConnection(['dbname' => 'postgres'] + $params);
        $database = (string) ($params['dbname'] ?? BehatKernel::DATABASE);
        if ($server->fetchOne('SELECT 1 FROM pg_database WHERE datname = ?', [$database]) === false) {
            $server->executeStatement('CREATE DATABASE ' . self::identifier($database));
        }
        $server->close();
        self::$databaseExists = true;
    }

    /** @param array<string, mixed> $input */
    private function console(array $input): void
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        Assert::assertSame(0, $application->run(new ArrayInput($input), $output), $output->fetch());
    }
}
