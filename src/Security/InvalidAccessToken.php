<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Security;

use ArchIM\AccessSymfonyBundle\Http\BearerTokenRequired;
use ArchIM\RuntimeSymfonyBundle\Http\Problem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * The `failure_handler` of the `access_token` authenticator: an access token that cannot be validated (signature,
 * issuer, audience, expiry) is answered `401` as `application/problem+json`, with the `Bearer` challenge and
 * `error="invalid_token"` (RFC 6750). Why the token was refused is logged by the firewall, not told to the caller.
 */
final readonly class InvalidAccessToken implements AuthenticationFailureHandlerInterface
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return Problem::of(new BearerTokenRequired('The access token is invalid', 'invalid_token'))->response();
    }
}
