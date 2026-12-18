<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Organization;
use App\Entity\User;
use App\Security\Role;
use DateTimeImmutable;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<User>
 */
final class UserFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return User::class;
    }

    /**
     * An organization admin: scoped to one association by the tenant filter.
     */
    public function admin(Organization $organization): self
    {
        return $this->with([
            'roles' => [Role::ADMIN->value],
            'organization' => $organization,
        ]);
    }

    /**
     * The association's owner — what App\User\OwnerAssigner makes of its first
     * account. Explicit here: factories bypass the assigner, so an owner only
     * exists in a test that asks for one.
     */
    public function owner(Organization $organization): self
    {
        return $this->with([
            'roles' => [Role::ADMIN->value, Role::OWNER->value],
            'organization' => $organization,
        ]);
    }

    /**
     * An account whose holder has never logged in: « Invitation en attente ».
     */
    public function invited(): self
    {
        return $this->with(['lastLoginAt' => null]);
    }

    /**
     * A platform super-admin: attached to no organization, which is what leaves
     * the tenant filter disabled on /platform.
     */
    public function superAdmin(): self
    {
        return $this->with([
            'roles' => [Role::SUPER_ADMIN->value],
            'organization' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        // An admin needs an association (User's ADMIN_NEEDS_ORGANIZATION), so the
        // default account is one, with its own. Lazy: admin(), owner() and
        // superAdmin() override it, and then no association is created.
        return [
            'email' => self::faker()->unique()->safeEmail(),
            'roles' => [Role::ADMIN->value],
            'organization' => OrganizationFactory::new(),
            // Active by default: most tests want an account in use, not an invitation.
            'lastLoginAt' => new DateTimeImmutable('-1 day'),
        ];
    }

    /**
     * `lastLoginAt` is written by a login only (User::recordLogin()), so it has no setter;
     * the factory sets it directly, including to null for invited().
     */
    protected function initialize(): static
    {
        return $this->instantiateWith(Instantiator::withConstructor()->alwaysForce('lastLoginAt'));
    }
}
