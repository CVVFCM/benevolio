<?php

declare(strict_types=1);

namespace App\Security\Exception;

use App\Entity\Organization;
use App\Exception\ExceptionInterface;
use App\ValueObject\Email;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * The SSO proved an address that is no volunteer of this association yet.
 *
 * Not a refusal: it is how a volunteer account begins, as a first mailed link is.
 * App\Security\VolunteerSsoFailureHandler stores the proven address and sends the person on
 * to « Mon profil ». It carries what the provider said about them, to pre-fill that page.
 *
 * Never serialized with what it carries: it is handled within the request that raised it.
 */
final class UnknownVolunteerException extends AuthenticationException implements ExceptionInterface
{
    public function __construct(
        public readonly Organization $organization,
        public readonly Email $email,
        public readonly ?string $firstName,
        public readonly ?string $lastName,
    ) {
        parent::__construct('No volunteer of this association has this address yet.');
    }
}
