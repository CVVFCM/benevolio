<?php

declare(strict_types=1);

namespace App\Tenant;

use App\Entity\Organization;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Resolves the tenant from the logged-in account, which is how the /admin
 * backoffice is scoped: an organization admin sees their own association and
 * nothing else, with no slug in the URL.
 *
 * Returns null for a platform super-admin, who is attached to no organization —
 * that is what leaves /platform unfiltered.
 *
 * Depends on TokenStorageInterface rather than the SecurityBundle Security
 * helper: it is the narrowest contract that answers "who is logged in", and it
 * keeps this class testable without a container.
 *
 * Runs after UrlPrefixTenantResolver (lower priority), and stays out of any request
 * whose address names an association. When that slug resolves nothing — unknown, or
 * deactivated — the answer is "no tenant", so a 404. Falling back to the account
 * here handed a logged-in admin their own association's form under any mistyped
 * public address, and filed the declaration there.
 *
 * TRAP — returns before touching the token when the request carries nothing to
 * authenticate with. Reading the token on a lazy firewall counts as using the
 * session, and Symfony then marks the response `private, must-revalidate`: every
 * response, since this runs on every request. That silently made the public home
 * page uncacheable and /health with it. (Symfony 8.1.1 did not count this first
 * read; 8.1.11 fixed that, which is how the leak surfaced.) The back office has no
 * remember-me cookie — the SSO logs a returning admin back in — so a session is the only
 * thing an admin can come back with.
 */
#[AsTaggedItem(priority: 0)]
final readonly class UserTenantResolver implements TenantResolver
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function resolve(Request $request): ?Organization
    {
        if ($request->attributes->has(UrlPrefixTenantResolver::ROUTE_ATTRIBUTE)) {
            return null;
        }

        if (!$request->hasPreviousSession()) {
            return null;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$user instanceof User) {
            return null;
        }

        $organization = $user->getOrganization();

        // A deactivated organization must not be reachable, even by its own admin.
        if (null === $organization || !$organization->isActive()) {
            return null;
        }

        return $organization;
    }
}
