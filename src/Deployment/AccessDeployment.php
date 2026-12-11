<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use ArchIM\Access\PublishedLanguage\AccessPermissions;
use ArchIM\Access\PublishedLanguage\AccountGateway;
use ArchIM\Access\PublishedLanguage\Command\GrantRole;
use ArchIM\Access\PublishedLanguage\Command\RegisterAccount;
use ArchIM\Access\PublishedLanguage\Exception\AccessRefused;
use ArchIM\Access\PublishedLanguage\Grant;
use ArchIM\Access\PublishedLanguage\PermissionCatalogueGateway;
use ArchIM\RuntimeSymfonyBundle\Installation\Installations;
use Ecotone\Messaging\Scheduling\EcotoneClockInterface;

/**
 * What every deploy of Access does once its migrations ran (ADR 0017): Access's own catalogue replaced, which defines
 * the shipped `administrator`; and, while Access is not installed yet, the accounts the deployment needs from the start
 * registered, active, and granted their roles everywhere, by the deployment itself (no granting account).
 *
 * The configuration is the installation's only: once every account of it is registered with its roles, Access is
 * installed (the runtime's `Installations`, ADR 0026) and later deploys leave the accounts to the administrators, so
 * that an account suspended or a role revoked stays so. Until then each step is a transaction of its own and changes
 * nothing when repeated, so an installation refused somewhere, for a role no catalogue defines yet, is completed by
 * deploying again. Without a first administrator Access is never installed: nobody could administer it afterwards.
 */
final readonly class AccessDeployment
{
    public const string NO_ADMINISTRATOR = 'No first administrator is configured: Access is not installed, as nobody could administer it';

    /** @param list<DeployedAccount> $accounts */
    public function __construct(
        private PermissionCatalogueGateway $catalogues,
        private AccountGateway $gateway,
        private Installations $installations,
        private EcotoneClockInterface $clock,
        private array $accounts,
    ) {}

    public function deploy(): Deployed
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $this->catalogues->replace(AccessPermissions::catalogue($now));
        $installedAt = $this->installations->installedAt(AccessPermissions::MODULE);
        if ($installedAt !== null) {
            return Deployed::alreadyInstalled($installedAt);
        }

        $refused = [];
        if (!array_any($this->accounts, static fn(DeployedAccount $account): bool => $account->administers())) {
            $refused[] = self::NO_ADMINISTRATOR;
        }
        foreach ($this->accounts as $account) {
            $register = new RegisterAccount($account->issuer, $account->subject, $account->kind, $now, $account->party);
            try {
                $this->gateway->register($register);
            } catch (AccessRefused $refusal) {
                $refused[] = \sprintf('%s: %s', $account, $refusal->getMessage());

                continue;
            }
            foreach ($account->roles as $role) {
                try {
                    $this->gateway->grant(new GrantRole($register->accountId, Grant::everywhere($role), $now));
                } catch (AccessRefused $refusal) {
                    $refused[] = \sprintf('%s: %s', $account, $refusal->getMessage());
                }
            }
        }
        if ($refused !== []) {
            return Deployed::refused($refused);
        }
        $this->installations->installed(AccessPermissions::MODULE, $now);

        return Deployed::installed(\count($this->accounts));
    }
}
