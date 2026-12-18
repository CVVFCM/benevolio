<?php

declare(strict_types=1);

namespace App\Security\Exception;

use App\Exception\ExceptionInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * The SSO named an address it has not verified.
 *
 * Accounts are found by email and self-registration is open on the realm, so an unverified
 * address is one anybody could have typed. Refused before any account is looked up — see
 * App\Security\RequireVerifiedEmail.
 *
 * Not one of the exceptions Symfony masks as « Bad credentials »: the person proved who
 * they are at the provider, and being told to verify their address is the whole remedy.
 */
final class UnverifiedEmailException extends AuthenticationException implements ExceptionInterface
{
    public function getMessageKey(): string
    {
        return 'Votre adresse électronique n\'est pas encore vérifiée.';
    }
}
