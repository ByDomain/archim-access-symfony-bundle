<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\AccountRecord;
use ArchIM\Access\ReadModel\PermissionGrantRecord;
use ArchIM\Access\TrustedIssuers;
use ArchIM\RuntimeSymfonyBundle\Http\Conflict;
use Ecotone\Messaging\Scheduling\DatePoint;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;
use Ecotone\Messaging\Support\ConcurrencyException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\OidcUser;

/** A registration racing another of the same account, which no scenario can make. */
final class AccountsControllerTest extends TestCase
{
    private const string ISSUER = 'https://issuer.archim.test/realms/archim';

    #[Test]
    public function a_registration_refused_for_the_same_one_carried_out_meanwhile_is_answered_as_a_repeat(): void
    {
        $response = $this->controller(self::registeredMeanwhile('person'))->register(self::registration('person'), self::administrator());

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
    }

    #[Test]
    public function a_registration_refused_for_another_one_carried_out_meanwhile_is_a_conflict(): void
    {
        $this->expectException(Conflict::class);

        $this->controller(self::registeredMeanwhile('client'))->register(self::registration('person'), self::administrator());
    }

    /** @return array{AccountGateway, AccessQueriesGateway} the account unknown at the first attempt, registered as `$kind` by the next */
    private function registeredMeanwhile(string $kind): array
    {
        $accounts = $this->createMock(AccountGateway::class);
        $accounts->expects(self::atLeastOnce())->method('register')->willReturnOnConsecutiveCalls(
            self::throwException(new ConcurrencyException('Concurrent modification')),
            null,
        );
        $ewa = new AccountRecord((string) AccountId::of(Issuer::of(self::ISSUER), Subject::of('ewa')), $kind, self::ISSUER, 'ewa', 'active', null, new \DateTimeImmutable('2026-12-01T10:00:00+00:00'), []);
        $ada = new AccountRecord((string) AccountId::of(Issuer::of(self::ISSUER), Subject::of('ada')), 'person', self::ISSUER, 'ada', 'active', null, new \DateTimeImmutable('2026-12-01T10:00:00+00:00'), []);
        $reads = 0;
        $queries = $this->createStub(AccessQueriesGateway::class);
        $queries->method('account')->willReturnCallback(static function (AccountId $id) use ($ada, $ewa, &$reads): ?AccountRecord {
            if ($id->equals(AccountId::ofString($ada->accountId))) {
                return $ada;
            }

            return $reads++ === 0 ? null : $ewa;
        });
        $queries->method('permissionsOf')->willReturn([new PermissionGrantRecord(AccessPermissions::MANAGE_ACCOUNTS, null, null)]);

        return [$accounts, $queries];
    }

    /** @param array{AccountGateway, AccessQueriesGateway} $gateways */
    private function controller(array $gateways): AccountsController
    {
        [$accounts, $queries] = $gateways;
        $clock = $this->createStub(EcotoneClockInterface::class);
        $clock->method('now')->willReturn(new DatePoint('2026-12-01T10:00:00+00:00'));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/access/v1/accounts/x');

        return new AccountsController($accounts, $queries, new Callers($queries, TrustedIssuers::of([self::ISSUER => false])), new RegisteredAccounts($queries, $clock), $urls);
    }

    private static function registration(string $kind): Request
    {
        return Request::create('/access/v1/accounts', 'POST', content: json_encode(['issuer' => self::ISSUER, 'subject' => 'ewa', 'kind' => $kind], \JSON_THROW_ON_ERROR));
    }

    private static function administrator(): OidcUser
    {
        return new OidcUser(sub: 'ada', additionalClaims: ['iss' => self::ISSUER]);
    }
}
