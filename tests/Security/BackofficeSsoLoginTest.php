<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Factory\OrganizationFactory;
use App\Factory\UserFactory;
use App\Tests\Support\FakeOidcProvider;
use App\Tests\Support\LogsInThroughSso;
use App\Tests\Support\ReloadsEntities;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

use const PHP_URL_QUERY;

/**
 * The back office logs in through the CDV Ardennes SSO only (#65): the account is found by
 * the verified email Keycloak names, and nothing else opens it.
 */
final class BackofficeSsoLoginTest extends WebTestCase
{
    use Factories;
    use LogsInThroughSso;
    use ReloadsEntities;
    use ResetDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        FakeOidcProvider::reset();
    }

    #[Test]
    public function an_anonymous_back_office_goes_straight_to_the_provider(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin');

        self::assertResponseRedirects();
        $authorization = FakeOidcProvider::readAuthorizationRequest((string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('http://localhost/oidc/callback', $authorization['redirect_uri']);
        self::assertSame(FakeOidcProvider::CLIENT_ID, $authorization['params']['client_id'] ?? null);
        self::assertSame('openid profile email', $authorization['params']['scope'] ?? null);
        self::assertSame('S256', $authorization['params']['code_challenge_method'] ?? null);
    }

    #[Test]
    public function an_admin_logs_in_and_lands_on_their_back_office(): void
    {
        $user = UserFactory::new()->admin(OrganizationFactory::createOne())->invited()->create(['email' => 'tresorier@jardins.test']);

        $this->logInThroughSso('/oidc/start', 'tresorier@jardins.test');

        self::assertResponseRedirects('/espace');
        $this->client->followRedirect();
        self::assertResponseRedirects('/admin');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // The first login ends « Invitation en attente ».
        self::assertTrue($this->reload($user)->hasLoggedIn());
    }

    #[Test]
    public function the_address_matches_whatever_its_case(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => 'Tresorier@Jardins.test']);

        $this->logInThroughSso('/oidc/start', 'tresorier@jardins.test');

        self::assertResponseRedirects('/espace');
    }

    #[Test]
    public function a_super_admin_lands_on_the_platform(): void
    {
        UserFactory::new()->superAdmin()->create(['email' => 'patron@plateforme.test']);

        $this->logInThroughSso('/oidc/start', 'patron@plateforme.test');
        $this->client->followRedirect();

        self::assertResponseRedirects('/platform');
    }

    /**
     * Self-registration is open on the realm: an unverified address is one anybody could
     * have typed, the treasurer's included.
     */
    #[Test]
    public function an_unverified_address_opens_nothing(): void
    {
        $user = UserFactory::new()->admin(OrganizationFactory::createOne())->invited()->create(['email' => 'tresorier@jardins.test']);

        $this->logInThroughSso('/oidc/start', 'tresorier@jardins.test', ['email_verified' => false]);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSelectorTextContains('.login__error', 'n\'est pas encore vérifiée');

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseRedirects();
        self::assertStringStartsWith(FakeOidcProvider::ISSUER.'/authorize', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertFalse($this->reload($user)->hasLoggedIn());
    }

    #[Test]
    public function an_address_the_provider_says_nothing_about_is_unverified(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => 'tresorier@jardins.test']);

        $authorization = $this->startSsoLogin('/oidc/start');
        $code = FakeOidcProvider::issueCode(['sub' => 'kc-1', 'email' => 'tresorier@jardins.test'], $authorization['nonce']);
        $this->client->request(Request::METHOD_GET, '/oidc/callback?'.http_build_query(['code' => $code, 'state' => $authorization['state']]));

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.login__error', 'n\'est pas encore vérifiée');
    }

    #[Test]
    public function an_address_with_no_account_is_told_so_and_offered_another_account(): void
    {
        $this->logInThroughSso('/oidc/start', 'inconnu@ailleurs.test');

        self::assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSelectorTextContains('.login__error', 'Aucun compte d\'administration');
        self::assertSame('/oidc/start?autre-compte=1', $crawler->selectLink('Utiliser un autre compte')->attr('href'));
    }

    /**
     * Keycloak answers from its open session without asking: retrying would land on the
     * same refusal forever. `prompt=login` makes it ask.
     */
    #[Test]
    public function another_account_makes_the_provider_ask_again(): void
    {
        self::assertArrayNotHasKey('prompt', $this->startSsoLogin('/oidc/start')['params']);
        self::assertSame('login', $this->startSsoLogin('/oidc/start?autre-compte=1')['params']['prompt'] ?? null);
    }

    #[Test]
    public function a_forged_callback_logs_nobody_in(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => 'tresorier@jardins.test']);

        $authorization = $this->startSsoLogin('/oidc/start');
        $code = FakeOidcProvider::issueCode(['sub' => 'kc-1', 'email' => 'tresorier@jardins.test', 'email_verified' => true], $authorization['nonce']);
        // Not the state this browser was given: a login started elsewhere.
        $this->client->request(Request::METHOD_GET, '/oidc/callback?'.http_build_query(['code' => $code, 'state' => 'forged']));

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.login__error', 'La connexion n\'a pas abouti');
    }

    #[Test]
    public function logging_out_ends_the_provider_session_too(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => 'tresorier@jardins.test']);
        $this->logInThroughSso('/oidc/start', 'tresorier@jardins.test');

        $this->client->request(Request::METHOD_GET, '/logout');

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(FakeOidcProvider::ISSUER.'/endsession?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertArrayHasKey('id_token_hint', $query);
        self::assertSame('http://localhost/', $query['post_logout_redirect_uri'] ?? null);

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseRedirects();
        self::assertStringStartsWith(FakeOidcProvider::ISSUER.'/authorize', (string) $this->client->getResponse()->headers->get('Location'));
    }

    #[Test]
    public function a_super_admin_acting_as_an_account_is_not_its_login(): void
    {
        $user = UserFactory::new()->admin(OrganizationFactory::createOne())->invited()->create();
        self::assertNull($this->reload($user)->getLastLoginAt());

        $this->client->loginUser(UserFactory::new()->superAdmin()->create());
        $this->client->request(Request::METHOD_GET, '/platform');

        self::assertFalse($this->reload($user)->hasLoggedIn());
    }
}
