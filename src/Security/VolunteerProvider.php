<?php

declare(strict_types=1);

namespace App\Security;

use App\Doctrine\Filter\OrganizationFilter;
use App\Entity\Organization;
use App\Entity\Person;
use App\Exception\InvalidValueObjectException;
use App\Repository\OrganizationRepository;
use App\Repository\PersonRepository;
use App\Security\Exception\UnknownVolunteerException;
use App\Tenant\UrlPrefixTenantResolver;
use App\ValueObject\Email;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

use function is_string;

/**
 * Loads the volunteer of the `volunteer` firewall: a Person.
 *
 * Two ways in, told apart by the attributes:
 * - **by id**, with none — the session refreshing its volunteer, and the remember-me cookie;
 * - **by email**, with the SSO's claims — for the association whose slug is in the callback's
 *   URL, /a/{slug}/connexion/sso/retour. One login is one association: the same address in
 *   another association is another Person. An address with no Person here yet is not a
 *   refusal but the start of an account — UnknownVolunteerException, which
 *   App\Security\VolunteerSsoFailureHandler turns into « Mon profil ».
 *
 * Whether the address is verified is not this class's question: App\Security\RequireVerifiedEmail
 * refuses the login before this runs.
 *
 * The tenant filter is suspended for every lookup. The firewall runs before
 * App\Tenant\TenantRequestListener arms the filter for this request, and under FrankenPHP
 * worker mode the EntityManager may still carry the filter armed by the previous request,
 * for another association — the volunteer would be logged out for having visited it.
 * Which association the volunteer may act for is App\Volunteer\CurrentVolunteer's
 * question, not the provider's.
 *
 * @implements AttributesBasedUserProviderInterface<Person>
 */
final readonly class VolunteerProvider implements AttributesBasedUserProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OrganizationRepository $organizations,
        private PersonRepository $people,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @param array<array-key, mixed> $attributes the SSO's claims, or nothing
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): Person
    {
        return $this->unfiltered(
            fn (): Person => [] === $attributes
                ? $this->byId($identifier)
                : $this->byEmail($identifier, $attributes),
        );
    }

    public function refreshUser(UserInterface $user): Person
    {
        if (!$user instanceof Person) {
            throw new UnsupportedUserException();
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return Person::class === $class || is_subclass_of($class, Person::class);
    }

    private function byId(string $identifier): Person
    {
        if (!Uuid::isValid($identifier)) {
            throw new UserNotFoundException();
        }

        $person = $this->entityManager->find(Person::class, Uuid::fromString($identifier));

        if (!$person instanceof Person) {
            throw new UserNotFoundException();
        }

        return $person;
    }

    /**
     * @param array<array-key, mixed> $claims
     */
    private function byEmail(string $identifier, array $claims): Person
    {
        $organization = $this->organizationOfTheRequest();

        try {
            $email = new Email($identifier);
        } catch (InvalidValueObjectException) {
            throw new UserNotFoundException();
        }

        return $this->people->findOneOfByEmail($organization, $email)
            ?? throw new UnknownVolunteerException($organization, $email, self::claim($claims, 'given_name'), self::claim($claims, 'family_name'));
    }

    /**
     * The association of the callback's URL. Unknown or inactive, nobody logs in there: the
     * page would be a 404 anyway.
     */
    private function organizationOfTheRequest(): Organization
    {
        $slug = $this->requestStack->getCurrentRequest()?->attributes->get(UrlPrefixTenantResolver::ROUTE_ATTRIBUTE);

        $organization = is_string($slug) ? $this->organizations->findActiveBySlug($slug) : null;

        return $organization ?? throw new UserNotFoundException();
    }

    /**
     * @param array<array-key, mixed> $claims
     */
    private static function claim(array $claims, string $name): ?string
    {
        $value = $claims[$name] ?? null;

        return is_string($value) && '' !== mb_trim($value) ? mb_trim($value) : null;
    }

    /**
     * @template T
     *
     * @param callable(): T $lookup
     *
     * @return T
     */
    private function unfiltered(callable $lookup): mixed
    {
        $filters = $this->entityManager->getFilters();
        $suspended = $filters->isEnabled(OrganizationFilter::NAME);
        if ($suspended) {
            $filters->suspend(OrganizationFilter::NAME);
        }

        try {
            return $lookup();
        } finally {
            if ($suspended) {
                $filters->restore(OrganizationFilter::NAME);
            }
        }
    }
}
