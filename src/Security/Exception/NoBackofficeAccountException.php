<?php

declare(strict_types=1);

namespace App\Security\Exception;

use App\Exception\ExceptionInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * The SSO named a verified address that no back-office account has.
 *
 * Accounts are created in benevolio, by email, before anyone logs in: a CDV Ardennes account
 * alone opens nothing here. Deliberately not a UserNotFoundException, which Symfony turns
 * into « Bad credentials »: the person has just proved they own the address, so telling them
 * it has no account here reveals nothing they could not learn, and is what they need to know.
 */
final class NoBackofficeAccountException extends AuthenticationException implements ExceptionInterface
{
    public function getMessageKey(): string
    {
        return 'Aucun compte d\'administration n\'existe pour cette adresse.';
    }
}
