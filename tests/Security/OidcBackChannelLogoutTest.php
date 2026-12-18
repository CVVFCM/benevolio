<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Factory\DeclarationFactory;
use App\Factory\OrganizationFactory;
use App\Factory\PersonFactory;
use App\Factory\UserFactory;
use App\Tests\Support\FakeOidcProvider;
use App\Tests\Support\LogsInThroughSso;
use App\ValueObject\Email;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Keycloak tells benevolio a session ended on its side (#65): one URL, both firewalls.
 */
final class OidcBackChannelLogoutTest extends WebTestCase
{
    use Factories;
    use LogsInThroughSso;
    use ResetDatabase;

    private const string EMAIL = 'tresorier@jardins.test';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        FakeOidcProvider::reset();
    }

    /**
     * A treasurer who is also a volunteer has two logins in one browser, made in one
     * Keycloak session: ending it ends both.
     */
    #[Test]
    public function a_logout_token_ends_the_back_office_and_the_volunteer_session(): void
    {
        $organization = OrganizationFactory::createOne(['slug' => 'les-jardins']);
        UserFactory::new()->admin($organization)->create(['email' => self::EMAIL]);
        $person = PersonFactory::new()->for($organization)->create(['email' => new Email(self::EMAIL)]);
        DeclarationFactory::new()->forPerson($person)->confirmed()->create();

        $this->logInThroughSso('/oidc/start', self::EMAIL, ['sid' => 'kc-session']);
        $this->logInThroughSso('/a/les-jardins/connexion/sso', self::EMAIL, ['sid' => 'kc-session']);
        $this->assertLoggedIn();

        // From Keycloak's server, not the browser: no session, no cookie.
        $browser = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_POST, '/oidc/backchannel-logout', ['logout_token' => FakeOidcProvider::logoutToken('kc-session')]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-cache, no-store, private');
        // In the database, beside the sessions: a deployment must not forget it.
        self::assertGreaterThan(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM cache_items'));
        foreach ($browser as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseRedirects();
        self::assertStringStartsWith(FakeOidcProvider::ISSUER.'/authorize', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseRedirects('/a/les-jardins/connexion');
    }

    #[Test]
    public function another_session_ending_leaves_this_one_alone(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => self::EMAIL]);
        $this->logInThroughSso('/oidc/start', self::EMAIL, ['sid' => 'kc-session']);

        $this->client->request(Request::METHOD_POST, '/oidc/backchannel-logout', ['logout_token' => FakeOidcProvider::logoutToken('another-session')]);
        self::assertResponseIsSuccessful();

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function a_token_the_provider_did_not_sign_is_refused(): void
    {
        UserFactory::new()->admin(OrganizationFactory::createOne())->create(['email' => self::EMAIL]);
        $this->logInThroughSso('/oidc/start', self::EMAIL, ['sid' => 'kc-session']);

        // The provider's header and claims, under a signature it never made.
        $token = FakeOidcProvider::logoutToken('kc-session');
        $forged = mb_substr($token, 0, (int) mb_strrpos($token, '.')).'.forged';
        $this->client->request(Request::METHOD_POST, '/oidc/backchannel-logout', ['logout_token' => $forged]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->client->request(Request::METHOD_POST, '/oidc/backchannel-logout');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseIsSuccessful();
    }

    private function assertLoggedIn(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseIsSuccessful();
    }
}
