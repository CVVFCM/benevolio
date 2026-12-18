<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\OidcAuthorizationRequestEvent;

/**
 * « Utiliser un autre compte »: asks Keycloak for the login form even with a session open.
 *
 * Someone logged in to Keycloak under an address with no account here is sent straight back
 * with the same refusal, as many times as they retry: Keycloak answers from its session
 * without asking anything. `prompt=login` makes it ask again, so they can pick another
 * account. The start URL carries `?autre-compte=1` to ask for it — see LoginController.
 */
final readonly class AnotherAccountPrompt
{
    public const string QUERY_PARAMETER = 'autre-compte';

    // Global: Symfony copies it onto both firewalls' dispatchers.
    #[AsEventListener]
    public function __invoke(OidcAuthorizationRequestEvent $event): void
    {
        if ($event->getRequest()->query->getBoolean(self::QUERY_PARAMETER)) {
            $event->setParam('prompt', 'login');
        }
    }
}
