<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle;

use ArchIM\Access\TrustedIssuers;

/**
 * The issuers Access trusts, from `archim_access.trusted_issuers`: built when the container makes the service, so that
 * an issuer may come from the environment of a container compiled when its image was built.
 */
final class ConfiguredIssuers
{
    /** @param list<array{issuer: string, activate_on_sign_in: bool}> $issuers */
    public static function trusted(array $issuers): TrustedIssuers
    {
        $activeAtOnce = [];
        foreach ($issuers as $issuer) {
            $activeAtOnce[$issuer['issuer']] = $issuer['activate_on_sign_in'];
        }

        return TrustedIssuers::of($activeAtOnce);
    }
}
