<?php

declare(strict_types=1);

namespace App\Tests\Support;

use LogicException;
use Symfony\Component\HttpFoundation\Request;

use function sprintf;

/**
 * Logs the test client in through the SSO, the way a browser does: opens the start URL,
 * follows the redirect to the provider (FakeOidcProvider), "logs in" there with the given
 * claims, and comes back to the callback with a code and the state.
 *
 * Everything but Keycloak's login form is real — the state, the nonce, PKCE, the token
 * exchange and the signature checks. The using class holds its client in `$this->client`
 * and calls FakeOidcProvider::reset() in setUp().
 */
trait LogsInThroughSso
{
    /**
     * Ends on the callback's response, not followed.
     *
     * @param string               $startPath `/oidc/start` for the back office, `/a/{slug}/connexion/sso` for a volunteer
     * @param array<string, mixed> $claims    over a verified `email`, a `sub` and a `sid`
     */
    private function logInThroughSso(string $startPath, string $email, array $claims = []): void
    {
        $authorization = $this->startSsoLogin($startPath);

        // The given claims win over these.
        $code = FakeOidcProvider::issueCode($claims + [
            'sub' => 'kc-'.hash('xxh64', mb_strtolower($email)),
            'email' => $email,
            'email_verified' => true,
            'sid' => 'session-'.hash('xxh64', $email),
        ], $authorization['nonce']);

        $this->client->request(Request::METHOD_GET, $authorization['redirect_uri'].'?'.http_build_query([
            'code' => $code,
            'state' => $authorization['state'],
        ]));
    }

    /**
     * Opens the start URL and reads the authorization request it redirected to.
     *
     * @return array{state: string, nonce: string, redirect_uri: string, params: array<string, string>}
     */
    private function startSsoLogin(string $startPath): array
    {
        $this->client->request(Request::METHOD_GET, $startPath);

        $location = $this->client->getResponse()->headers->get('Location')
            ?? throw new LogicException(sprintf('%s did not redirect to the provider.', $startPath));

        return FakeOidcProvider::readAuthorizationRequest($location);
    }
}
