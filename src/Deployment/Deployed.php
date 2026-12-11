<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

/** What a deploy of Access did with the accounts of the deployment's configuration. */
final readonly class Deployed
{
    /** @param list<string> $refused */
    private function __construct(
        public ?\DateTimeImmutable $installedBefore,
        public int $accounts,
        public array $refused,
    ) {}

    /** Access was installed by an earlier deploy: the configuration was not applied. */
    public static function alreadyInstalled(\DateTimeImmutable $at): self
    {
        return new self($at, 0, []);
    }

    /** Every account of the configuration is registered with its roles: Access is installed. */
    public static function installed(int $accounts): self
    {
        return new self(null, $accounts, []);
    }

    /**
     * Access refused some of the configuration, the rest being deployed: not installed yet.
     *
     * @param non-empty-list<string> $refused
     */
    public static function refused(array $refused): self
    {
        return new self(null, 0, $refused);
    }
}
