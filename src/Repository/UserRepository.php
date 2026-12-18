<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

use function count;

/**
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * The account an SSO login names, whatever the case of either address: Keycloak hands
     * emails back lowercased, and accounts were typed by hand.
     *
     * Two accounts differing only by case would both match; neither is returned then, so
     * the login is refused rather than handed to whichever row the database lists first.
     */
    public function findOneByEmailInsensitive(string $email): ?User
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        return 1 === count($users) ? $users[0] : null;
    }

    /**
     * Filtered in PHP rather than in SQL: `roles` is a `json` column, which DQL
     * cannot look into, and an association has a handful of accounts at most.
     */
    public function findOwnerOf(Organization $organization): ?User
    {
        return array_find(
            $this->findBy(['organization' => $organization]),
            static fn (User $user): bool => $user->isOwner(),
        );
    }

    public function organizationHasOwner(Organization $organization): bool
    {
        return null !== $this->findOwnerOf($organization);
    }

    /**
     * The association's accounts that have logged in at least once, in a stable order: the
     * ones an alert is worth sending to. An invitation nobody has used yet gets nothing.
     *
     * @return list<User>
     */
    public function findActiveOf(Organization $organization): array
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->andWhere('u.organization = :organization')
            ->andWhere('u.lastLoginAt IS NOT NULL')
            ->setParameter('organization', $organization->getId(), 'uuid')
            ->orderBy('u.email', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * Narrows a query on `$alias` to one organization's accounts.
     *
     * User is not TenantAware — the tenant filter must never touch the user
     * provider — so the /admin listing scopes itself with this.
     */
    public function scopeToOrganization(QueryBuilder $queryBuilder, string $alias, Organization $organization): QueryBuilder
    {
        return $queryBuilder
            ->andWhere($alias.'.organization = :scoped_organization')
            ->setParameter('scoped_organization', $organization->getId(), 'uuid');
    }
}
