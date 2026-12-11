<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Behat;

use Psr\Clock\ClockInterface;

/** Now in the scenarios: for Access's commands and for the firewall checking a token's expiry alike. */
final class FixedClock implements ClockInterface
{
    public const string NOW = '2026-12-01T10:00:00.000000+00:00';

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }
}
