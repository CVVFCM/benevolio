<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Exception\NoBackofficeAccountException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Loads the back-office account of the `main` firewall, by email.
 *
 * Three callers: the SSO, which names a verified email and hands its claims as attributes;
 * the session, which reloads the account on every request; and `switch_user`, which names
 * the account a super-admin acts as. All three by email, whatever its case — Keycloak
 * lowercases addresses, and accounts were typed by hand.
 *
 * Whether the address is verified is not this class's question:
 * App\Security\RequireVerifiedEmail refuses the login before any account is looked up.
 *
 * @implements AttributesBasedUserProviderInterface<User>
 */
final readonly class BackofficeUserProvider implements AttributesBasedUserProviderInterface
{
    public function __construct(
        private UserRepository $users,
    ) {
    }

    /**
     * @param array<array-key, mixed> $attributes the SSO's claims, or nothing
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): User
    {
        $user = $this->users->findOneByEmailInsensitive($identifier);

        if (null !== $user) {
            return $user;
        }

        // The SSO's caller is told plainly; the session and switch_user get Symfony's own.
        if ([] !== $attributes) {
            throw new NoBackofficeAccountException();
        }

        $exception = new UserNotFoundException();
        $exception->setUserIdentifier($identifier);

        throw $exception;
    }

    public function refreshUser(UserInterface $user): User
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return User::class === $class || is_subclass_of($class, User::class);
    }
}
