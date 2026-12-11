<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\AccountRecord;
use ArchIM\Access\ReadModel\GrantRecord;
use ArchIM\Access\TrustedIssuers;
use Ecotone\Messaging\Scheduling\DatePoint;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;
use Ecotone\Messaging\Support\ConcurrencyException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\OidcUser;

/**
 * What the scenarios cannot reach through the API: two first sign-ins of one subject at once, where the one the event
 * store refuses is carried out again and finds the account the other registered.
 */
final class MeControllerTest extends TestCase
{
    private const string ISSUER = 'https://issuer.archim.test/realms/archim';

    #[Test]
    public function a_sign_in_refused_for_one_registering_the_subject_meanwhile_is_answered_with_its_account(): void
    {
        $accounts = $this->createMock(AccountGateway::class);
        $accounts->expects(self::exactly(2))->method('registerOnSignIn')->willReturnOnConsecutiveCalls(
            self::throwException(new ConcurrencyException('Concurrent modification')),
            null,
        );
        $queries = $this->createStub(AccessQueriesGateway::class);
        $queries->method('account')->willReturn(new AccountRecord('0b8e3c1e-4444-4a6b-9c1d-000000000002', 'person', self::ISSUER, 'ewa', 'awaiting_activation', null, new \DateTimeImmutable('2026-12-01T10:00:00+00:00'), []));

        $response = $this->controller($accounts, $queries)->me(new OidcUser(sub: 'ewa', additionalClaims: ['iss' => self::ISSUER]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ewa', json_decode((string) $response->getContent(), true)['subject']);
    }

    #[Test]
    public function the_account_is_answered_with_its_party_and_its_grants(): void
    {
        $queries = $this->createStub(AccessQueriesGateway::class);
        $queries->method('account')->willReturn(new AccountRecord(
            '0b8e3c1e-4444-4a6b-9c1d-000000000001',
            'person',
            self::ISSUER,
            'ewa',
            'active',
            '0b8e3c1e-4444-4a6b-9c1d-0000000000aa',
            new \DateTimeImmutable('2026-12-01T10:00:00+00:00'),
            [
                new GrantRecord('administrator', null, null, new \DateTimeImmutable('2026-12-02T10:00:00+00:00')),
                new GrantRecord('editor', 'catalog', 'summer', new \DateTimeImmutable('2026-12-03T10:00:00+00:00')),
            ],
        ));

        $response = $this->controller($this->createStub(AccountGateway::class), $queries)->me(new OidcUser(sub: 'ewa', additionalClaims: ['iss' => self::ISSUER]));

        self::assertSame([
            'accountId' => '0b8e3c1e-4444-4a6b-9c1d-000000000001',
            'kind' => 'person',
            'issuer' => self::ISSUER,
            'subject' => 'ewa',
            'status' => 'active',
            'partyId' => '0b8e3c1e-4444-4a6b-9c1d-0000000000aa',
            'registeredAt' => '2026-12-01T10:00:00.000000+00:00',
            'grants' => [
                ['role' => 'administrator', 'resource' => null, 'grantedAt' => '2026-12-02T10:00:00.000000+00:00'],
                ['role' => 'editor', 'resource' => ['kind' => 'catalog', 'id' => 'summer'], 'grantedAt' => '2026-12-03T10:00:00.000000+00:00'],
            ],
        ], json_decode((string) $response->getContent(), true));
    }

    #[Test]
    public function a_caller_signed_in_otherwise_than_with_an_access_token_is_not_answered(): void
    {
        $this->expectException(BearerTokenRequired::class);

        $this->controller($this->createStub(AccountGateway::class), $this->createStub(AccessQueriesGateway::class))->me(new InMemoryUser('ewa', null));
    }

    #[Test]
    public function a_token_naming_no_issuer_is_not_answered(): void
    {
        $this->expectException(BearerTokenRequired::class);
        $this->expectExceptionMessage('The access token names no issuer');

        $this->controller($this->createStub(AccountGateway::class), $this->createStub(AccessQueriesGateway::class))->me(new OidcUser(sub: 'ewa'));
    }

    private function controller(AccountGateway $accounts, AccessQueriesGateway $queries): MeController
    {
        $clock = $this->createStub(EcotoneClockInterface::class);
        $clock->method('now')->willReturn(new DatePoint('2026-12-01T10:00:00+00:00'));

        return new MeController($accounts, new Callers($queries, TrustedIssuers::of([self::ISSUER => false])), new RegisteredAccounts($queries, $clock));
    }
}
