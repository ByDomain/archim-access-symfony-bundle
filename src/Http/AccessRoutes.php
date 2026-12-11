<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

final class AccessRoutes
{
    public const string PREFIX = '/access/v1';
    public const string ME = self::PREFIX . '/me';

    /** The name of the route of one account, for its `Location`. */
    public const string ACCOUNT = 'archim_access_account';

    /** The name of the route of one role, for its `Location`. */
    public const string ROLE = 'archim_access_role';
}
