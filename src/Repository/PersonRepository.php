<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\Person;
use App\ValueObject\Email;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function count;

/**
 * @extends ServiceEntityRepository<Person>
 */
final class PersonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Person::class);
    }

    /**
     * Backs the find-or-create in App\Declaration\DeclarationSubmitter.
     *
     * No organization argument: Person is TenantAware, so OrganizationFilter has
     * already restricted this query to the current tenant. Calling it from a CLI
     * context — where the filter is off by design — would match across tenants.
     */
    public function findOneByEmail(Email $email): ?Person
    {
        return $this->findOneBy(['email' => $email->value]);
    }

    /**
     * The volunteer an SSO login names in one association, whatever the case of either
     * address: Keycloak hands emails back lowercased, and the public form kept what was
     * typed. Two people differing only by case would both match; neither is returned then.
     *
     * Scoped by argument, not by the filter: App\Security\VolunteerProvider runs before
     * App\Tenant\TenantRequestListener arms it.
     */
    public function findOneOfByEmail(Organization $organization, Email $email): ?Person
    {
        /** @var list<Person> $people */
        $people = $this->createQueryBuilder('p')
            ->andWhere('p.organization = :organization')
            ->andWhere('LOWER(p.email) = LOWER(:email)')
            ->setParameter('organization', $organization->getId(), 'uuid')
            ->setParameter('email', $email->value)
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        return 1 === count($people) ? $people[0] : null;
    }
}
