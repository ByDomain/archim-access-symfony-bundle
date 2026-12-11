<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Http;

use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/** A request of the API without a valid access token: `401` with the `Bearer` challenge (RFC 6750). */
final class BearerTokenRequired extends UnauthorizedHttpException
{
    public function __construct(string $message = 'An access token is required', ?string $error = null)
    {
        parent::__construct($error === null ? 'Bearer' : \sprintf('Bearer error="%s"', $error), $message);
    }
}
