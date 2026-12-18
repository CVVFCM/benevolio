<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use LogicException;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function is_string;
use function sprintf;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_QUERY;

/**
 * Stands in for Keycloak in the test environment: the callback of the MockHttpClient both
 * firewalls reach the provider through (`oidc.http_client`, config/packages/oidc.yaml).
 *
 * It serves the discovery document, the signing keys and the token endpoint, and signs real
 * ID tokens with a real RSA key — so Symfony's own checks all run: signature, issuer,
 * audience, nonce, expiry. Nothing about the login itself is faked except who is behind it.
 *
 * Its state is static, on purpose: the test client reboots the kernel between requests,
 * which builds a new instance of this service each time, and a login spans two requests.
 * reset() in each test's setUp() — see LogsInThroughSso.
 */
final class FakeOidcProvider
{
    public const string ISSUER = 'https://sso.benevolio.test/default';
    public const string CLIENT_ID = 'benevolio';
    public const string CLIENT_SECRET = 'test-secret';
    private const string KEY_ID = 'test-key';

    /** One per run: generating an RSA key is the slow part. */
    private static ?JWK $key = null;

    /** @var array<string, array<string, mixed>> the claims each pending code stands for */
    private static array $codes = [];

    /** @var list<array{method: string, url: string, body: string}> */
    private static array $requests = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $body = $options['body'] ?? '';
        self::$requests[] = ['method' => $method, 'url' => $url, 'body' => is_string($body) ? $body : ''];

        return match (strtok($url, '?')) {
            self::ISSUER.'/.well-known/openid-configuration' => new JsonMockResponse(self::discovery()),
            self::ISSUER.'/jwks' => new JsonMockResponse(['keys' => [self::key()->toPublic()->all()]]),
            self::ISSUER.'/token' => $this->token(is_string($body) ? $body : ''),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    public static function reset(): void
    {
        self::$codes = [];
        self::$requests = [];
    }

    /**
     * What the provider hands back after a login: a code, to which these claims and the
     * authorization request's nonce are bound until the token endpoint exchanges it.
     *
     * @param array<string, mixed> $claims
     */
    public static function issueCode(array $claims, string $nonce): string
    {
        $code = bin2hex(random_bytes(16));
        self::$codes[$code] = ['nonce' => $nonce] + $claims;

        return $code;
    }

    /**
     * A back-channel logout token for the provider session $sid, signed by the provider.
     */
    public static function logoutToken(string $sid): string
    {
        $now = time();

        return self::sign([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 120,
            'jti' => bin2hex(random_bytes(8)),
            'sid' => $sid,
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []],
        ], 'logout+jwt');
    }

    /**
     * Every request the application sent the provider.
     *
     * @return list<array{method: string, url: string, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * Reads the authorization request the application redirected to, as Keycloak would.
     *
     * @return array{state: string, nonce: string, redirect_uri: string, params: array<string, string>}
     */
    public static function readAuthorizationRequest(string $location): array
    {
        if (!str_starts_with($location, self::ISSUER.'/authorize?')) {
            throw new LogicException(sprintf('Not an authorization request to the fake provider: %s', $location));
        }

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $params = [];
        foreach ($query as $name => $value) {
            if (is_string($value)) {
                $params[(string) $name] = $value;
            }
        }

        return [
            'state' => $params['state'] ?? throw new LogicException('The authorization request carries no "state".'),
            'nonce' => $params['nonce'] ?? throw new LogicException('The authorization request carries no "nonce".'),
            'redirect_uri' => $params['redirect_uri'] ?? throw new LogicException('The authorization request carries no "redirect_uri".'),
            'params' => $params,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function discovery(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'/authorize',
            'token_endpoint' => self::ISSUER.'/token',
            'jwks_uri' => self::ISSUER.'/jwks',
            'end_session_endpoint' => self::ISSUER.'/endsession',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
            'backchannel_logout_supported' => true,
            'backchannel_logout_session_supported' => true,
        ];
    }

    private function token(string $body): ResponseInterface
    {
        parse_str($body, $form);
        $code = $form['code'] ?? null;

        if (!is_string($code) || !isset(self::$codes[$code])) {
            return new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 400]);
        }

        $claims = self::$codes[$code];
        // A code is spent once, as Keycloak's are.
        unset(self::$codes[$code]);

        $now = time();
        $idToken = self::sign($claims + [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 300,
        ], 'JWT');

        return new JsonMockResponse([
            'access_token' => bin2hex(random_bytes(16)),
            'token_type' => 'Bearer',
            'expires_in' => 300,
            'id_token' => $idToken,
        ]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function sign(array $claims, string $type): string
    {
        $payload = json_encode($claims, JSON_THROW_ON_ERROR);

        $jws = new JWSBuilder(new AlgorithmManager([new RS256()]))
            ->create()
            ->withPayload($payload)
            ->addSignature(self::key(), ['alg' => 'RS256', 'kid' => self::KEY_ID, 'typ' => $type])
            ->build();

        return new CompactSerializer()->serialize($jws, 0);
    }

    private static function key(): JWK
    {
        return self::$key ??= new JWKFactory()->rsa(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => self::KEY_ID]);
    }
}
