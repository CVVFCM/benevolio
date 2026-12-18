<?php

declare(strict_types=1);

namespace App\Tests\Controller\Volunteer;

use App\Entity\Organization;
use App\Entity\Person;
use App\Factory\DeclarationFactory;
use App\Factory\OrganizationFactory;
use App\Factory\PersonFactory;
use App\Tests\Support\FakeOidcProvider;
use App\Tests\Support\LogsInThroughSso;
use App\Tests\Support\ReloadsEntities;
use App\ValueObject\Email;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

use const PHP_URL_QUERY;

/**
 * A volunteer logs in to one association's space through the CDV Ardennes SSO (#65), beside
 * the mailed link: found by the verified email, in the association of the URL.
 */
final class VolunteerSsoLoginTest extends WebTestCase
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
    public function the_login_page_offers_the_sso_beside_the_mailed_link(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);

        $crawler = $this->client->request(Request::METHOD_GET, '/a/les-jardins/connexion');

        self::assertSame('/a/les-jardins/connexion/sso', $crawler->selectLink('Se connecter avec CDV Ardennes')->attr('href'));
        self::assertSelectorExists('button:contains("Recevoir un lien")');
    }

    #[Test]
    public function the_provider_brings_the_volunteer_back_to_their_associations_address(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);

        $authorization = $this->startSsoLogin('/a/les-jardins/connexion/sso');

        self::assertSame('http://localhost/a/les-jardins/connexion/sso/retour', $authorization['redirect_uri']);
    }

    #[Test]
    public function a_known_volunteer_is_logged_in_to_that_association(): void
    {
        $organization = OrganizationFactory::createOne(['slug' => 'les-jardins']);
        $this->volunteerOf($organization, 'Camille@Example.test');

        // Keycloak lowercases; the form kept what was typed.
        $this->logInThroughSso('/a/les-jardins/connexion/sso', 'camille@example.test');

        self::assertResponseRedirects('/a/les-jardins/declaration');
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseIsSuccessful();
    }

    /**
     * One login is one association: the same address is another Person elsewhere, and a
     * login through B's address never opens A's.
     */
    #[Test]
    public function a_volunteer_of_one_association_is_unknown_through_another(): void
    {
        $jardins = OrganizationFactory::createOne(['slug' => 'les-jardins']);
        OrganizationFactory::createOne(['slug' => 'la-voile']);
        $this->volunteerOf($jardins, 'camille@example.test');

        $this->logInThroughSso('/a/la-voile/connexion/sso', 'camille@example.test');

        // Not refused: the start of an account in la-voile, as a first mailed link is.
        self::assertResponseRedirects('/a/la-voile/profil');
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseRedirects('/a/les-jardins/connexion');
        $this->client->request(Request::METHOD_GET, '/a/la-voile/mes-declarations');
        self::assertResponseRedirects('/a/la-voile/connexion');
    }

    #[Test]
    public function a_new_address_creates_the_volunteer_from_a_prefilled_profile(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);

        $this->logInThroughSso('/a/les-jardins/connexion/sso', 'nouveau@example.test', [
            'given_name' => 'Camille',
            'family_name' => 'Neuve',
        ]);

        self::assertResponseRedirects('/a/les-jardins/profil');
        $crawler = $this->client->followRedirect();
        self::assertSame('Camille', $crawler->filter('[name="volunteer_profile[identity][firstName]"]')->attr('value'));
        self::assertSame('Neuve', $crawler->filter('[name="volunteer_profile[identity][lastName]"]')->attr('value'));

        $this->client->submitForm('Créer mon espace', [
            'volunteer_profile[identity][addressStreet]' => 'rue des Lilas',
            'volunteer_profile[identity][addressPostcode]' => '44000',
            'volunteer_profile[identity][addressCity]' => 'Nantes',
        ]);
        self::assertResponseRedirects('/a/les-jardins/declaration');

        $person = $this->findOne(Person::class, ['email' => 'nouveau@example.test']);
        self::assertSame('Camille Neuve', $person->getFullName());
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function an_unverified_address_logs_nobody_in_and_proves_nothing(): void
    {
        $organization = OrganizationFactory::createOne(['slug' => 'les-jardins']);
        $this->volunteerOf($organization, 'camille@example.test');

        $this->logInThroughSso('/a/les-jardins/connexion/sso', 'camille@example.test', ['email_verified' => false]);

        self::assertResponseRedirects('/a/les-jardins/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert--danger', 'pas encore vérifiée');

        $this->client->request(Request::METHOD_GET, '/a/les-jardins/mes-declarations');
        self::assertResponseRedirects('/a/les-jardins/connexion');
        // Nor does it reach « Mon profil » as a proven address.
        $this->client->request(Request::METHOD_GET, '/a/les-jardins/profil');
        self::assertResponseRedirects('/a/les-jardins/connexion');
    }

    #[Test]
    public function a_failed_login_goes_back_to_the_login_page(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);

        $authorization = $this->startSsoLogin('/a/les-jardins/connexion/sso');
        $this->client->request(Request::METHOD_GET, $authorization['redirect_uri'].'?'.http_build_query([
            'error' => 'access_denied',
            'state' => $authorization['state'],
        ]));

        self::assertResponseRedirects('/a/les-jardins/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert--danger', 'n\'a pas abouti');
    }

    #[Test]
    public function an_unknown_association_has_no_sso(): void
    {
        $this->client->request(Request::METHOD_GET, '/a/nulle-part/connexion/sso');

        self::assertResponseRedirects();
        $authorization = FakeOidcProvider::readAuthorizationRequest((string) $this->client->getResponse()->headers->get('Location'));

        $code = FakeOidcProvider::issueCode(['sub' => 'kc-1', 'email' => 'camille@example.test', 'email_verified' => true], $authorization['nonce']);
        $this->client->request(Request::METHOD_GET, $authorization['redirect_uri'].'?'.http_build_query(['code' => $code, 'state' => $authorization['state']]));

        self::assertResponseRedirects('/a/nulle-part/connexion');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function logging_out_ends_the_provider_session_and_comes_back_to_the_form(): void
    {
        $organization = OrganizationFactory::createOne(['slug' => 'les-jardins']);
        $this->volunteerOf($organization, 'camille@example.test');
        $this->logInThroughSso('/a/les-jardins/connexion/sso', 'camille@example.test');

        $crawler = $this->client->request(Request::METHOD_GET, '/a/les-jardins/declaration');
        $this->client->submit($crawler->selectButton('Se déconnecter')->form());

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(FakeOidcProvider::ISSUER.'/endsession?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('http://localhost/a/les-jardins/declaration', $query['post_logout_redirect_uri'] ?? null);
    }

    private function volunteerOf(Organization $organization, string $email): Person
    {
        $person = PersonFactory::new()->for($organization)->create(['email' => new Email($email)]);
        DeclarationFactory::new()->forPerson($person)->confirmed()->create();

        return $person;
    }
}
