<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Ecotone;

use ArchIM\Access\Infrastructure\AccessAssembly;
use Ecotone\Messaging\Attribute\ServiceContext;

/** Access's channels in a kernel, from its assembly. */
final class AccessContext
{
    /** @return list<object> */
    #[ServiceContext]
    public function channels(): array
    {
        return new AccessAssembly()->extensionObjects();
    }
}
