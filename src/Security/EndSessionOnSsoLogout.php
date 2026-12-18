<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\Exception\OidcSessionEndedException;

/**
 * Ends the whole session when Keycloak said its session had ended.
 *
 * Symfony only drops the security token, on the next request after the back-channel logout
 * (App\Controller\Security\OidcBackChannelLogoutController). The session would keep what a
 * logout clears — the declaration draft, a proven volunteer address — so it is invalidated,
 * as « Se déconnecter » would.
 */
final readonly class EndSessionOnSsoLogout
{
    #[AsEventListener]
    public function __invoke(TokenDeauthenticatedEvent $event): void
    {
        if ($event->getException() instanceof OidcSessionEndedException) {
            $event->getRequest()->getSession()->invalidate();
        }
    }
}
