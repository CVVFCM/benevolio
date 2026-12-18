<?php

declare(strict_types=1);

namespace App\Volunteer;

use App\Tenant\UrlPrefixTenantResolver;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

use function is_string;

/**
 * After « Se déconnecter », back to that association's declaration form.
 *
 * Only for a volunteer the mailed link logged in. One the SSO logged in has already been
 * sent to Keycloak to end its session there (Symfony's OidcEndSessionListener runs first),
 * and Keycloak brings them back to the same form.
 */
#[AsEventListener(event: LogoutEvent::class, dispatcher: 'security.event_dispatcher.volunteer')]
final readonly class VolunteerLogoutListener
{
    /** The token attribute an SSO login carries, and a link login does not. */
    private const string SSO_ID_TOKEN = 'oidc_id_token';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        // Symfony's own listener has already sent this one to Keycloak's end_session.
        if (true === $event->getToken()?->hasAttribute(self::SSO_ID_TOKEN)) {
            return;
        }

        $slug = $event->getRequest()->attributes->get(UrlPrefixTenantResolver::ROUTE_ATTRIBUTE);

        if (is_string($slug)) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('declaration', ['organizationSlug' => $slug])));
        }
    }
}
