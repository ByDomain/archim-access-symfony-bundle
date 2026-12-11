<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountId;
use ArchIM\Access\PublishedLanguage\Issuer;
use ArchIM\Access\PublishedLanguage\Subject;
use ArchIM\Access\ReadModel\AccessQueriesGateway;
use ArchIM\Access\ReadModel\AccountRecord;
use ArchIM\Access\ReadModel\PermissionGrantRecord;
use ArchIM\Access\TrustedIssuers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\User\OidcUser;

/** The scenarios cover the callers Access refuses; these are the ones a scenario cannot make. */
final class CallersTest extends TestCase
{
    private const string ISSUER = 'https://issuer.archim.test/realms/archim';

    #[Test]
    public function an_administrator_of_an_issuer_no_longer_trusted_is_refused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        new Callers($this->administrator(), TrustedIssuers::none())->authorised(self::caller(), AccessPermissions::MANAGE_ACCOUNTS);
    }

    #[Test]
    public function an_administrator_of_a_trusted_issuer_is_answered_with_its_account(): void
    {
        self::assertTrue(
            AccountId::of(Issuer::of(self::ISSUER), Subject::of('ada'))->equals(
                new Callers($this->administrator(), TrustedIssuers::of([self::ISSUER => false]))->authorised(self::caller(), AccessPermissions::MANAGE_ACCOUNTS),
            ),
        );
    }

    private function administrator(): AccessQueriesGateway
    {
        $queries = $this->createStub(AccessQueriesGateway::class);
        $queries->method('account')->willReturn(new AccountRecord((string) AccountId::of(Issuer::of(self::ISSUER), Subject::of('ada')), 'person', self::ISSUER, 'ada', 'active', null, new \DateTimeImmutable('2026-12-01T10:00:00+00:00'), []));
        $queries->method('permissionsOf')->willReturn([new PermissionGrantRecord(AccessPermissions::MANAGE_ACCOUNTS, null, null)]);

        return $queries;
    }

    private static function caller(): OidcUser
    {
        return new OidcUser(sub: 'ada', additionalClaims: ['iss' => self::ISSUER]);
    }
}
