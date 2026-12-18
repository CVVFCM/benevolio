<?php

declare(strict_types=1);

namespace App\Controller\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Oidc\OidcBackChannelLogout;

use function is_string;
use function sprintf;

/**
 * Where Keycloak posts a logout token when a session ends on its side (OpenID Connect
 * Back-Channel Logout): the user logged out of another CDV Ardennes application, or of
 * Keycloak itself.
 *
 * Symfony gives each firewall its own endpoint, and records the ended sessions per firewall.
 * A Keycloak client has ONE back-channel URL, and both firewalls log in through the same
 * client — so this is the URL Keycloak knows, and it hands the token to both. Each then
 * refuses, on its next request, a login made in that Keycloak session.
 *
 * The token is the credential: anyone can reach this URL, and only a token the provider
 * signed is acted on. Answers as Symfony's own endpoint does (§ 2.8): 200 on success, 400
 * with an OAuth error otherwise, never cached.
 */
#[Route(path: '/oidc/backchannel-logout', name: 'oidc_backchannel_logout', methods: [Request::METHOD_POST])]
final readonly class OidcBackChannelLogoutController
{
    private const string PARAMETER = 'logout_token';

    private const array HEADERS = [
        'Cache-Control' => 'no-cache, no-store',
        'Pragma' => 'no-cache',
    ];

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.backchannel_logout.main')]
        private OidcBackChannelLogout $backOffice,
        #[Autowire(service: 'security.authenticator.oidc_login.backchannel_logout.volunteer')]
        private OidcBackChannelLogout $volunteers,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $token = $request->request->all()[self::PARAMETER] ?? null;

        if (!is_string($token) || '' === $token) {
            return self::error(sprintf('The request carries no "%s" parameter.', self::PARAMETER));
        }

        try {
            // The first verifies the token; the second cannot then refuse it.
            $this->backOffice->logout($token);
            $this->volunteers->logout($token);
        } catch (AuthenticationException $exception) {
            return self::error($exception->getMessage());
        }

        return new Response('', Response::HTTP_OK, self::HEADERS);
    }

    private static function error(string $description): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'invalid_request', 'error_description' => $description],
            Response::HTTP_BAD_REQUEST,
            self::HEADERS,
        );
    }
}
