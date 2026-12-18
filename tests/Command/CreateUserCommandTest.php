<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Factory\OrganizationFactory;
use App\Security\Role;
use App\Tests\Support\ReloadsEntities;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * The command that makes a fresh deployment reachable at all. It takes no password: the
 * account's holder logs in through the SSO with its address (#65).
 */
final class CreateUserCommandTest extends KernelTestCase
{
    use Factories;
    use ReloadsEntities;
    use ResetDatabase;

    private CommandTester $command;

    protected function setUp(): void
    {
        // bootKernel()'s return value, not self::$kernel: the property is declared
        // nullable and Application's constructor is not.
        $kernel = self::bootKernel();

        $this->command = new CommandTester(
            new Application($kernel)->find('app:user:create'),
        );
    }

    #[Test]
    public function it_creates_an_association_administrator(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);
        $this->entityManager()->clear();

        $this->command->execute([
            'email' => 'tresorier@les-jardins.test',
            '--organization' => 'les-jardins',
        ]);

        $this->command->assertCommandIsSuccessful();
        $user = $this->user('tresorier@les-jardins.test');
        self::assertTrue($user->hasRole(Role::ADMIN));
        self::assertNotNull($user->getOrganization());
        self::assertSame('les-jardins', $user->getOrganization()->getSlug());
    }

    /**
     * What a script — `composer reset`, a deployment — relies on: nothing is asked, so a
     * non-interactive run cannot hang on a prompt. The account waits for its first SSO login.
     */
    #[Test]
    public function it_asks_for_nothing_and_the_account_awaits_its_first_login(): void
    {
        $this->command->execute(['email' => 'patron@plateforme.test', '--role' => 'super-admin'], ['interactive' => false]);

        $this->command->assertCommandIsSuccessful();
        self::assertStringContainsString('compte CDV Ardennes', $this->display());
        self::assertFalse($this->user('patron@plateforme.test')->hasLoggedIn());
    }

    /**
     * On a fresh deployment the first account the command creates is the one that
     * has to own the association — App\User\OwnerAssigner, called here explicitly.
     */
    #[Test]
    public function the_first_admin_of_an_association_becomes_its_owner(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);

        $this->command->execute(['email' => 'premier@jardins.test', '--organization' => 'les-jardins']);
        $this->command->assertCommandIsSuccessful();
        self::assertStringContainsString('Responsable de l\'association', $this->command->getDisplay());

        $this->command->execute(['email' => 'second@jardins.test', '--organization' => 'les-jardins']);
        $this->command->assertCommandIsSuccessful();

        self::assertTrue($this->user('premier@jardins.test')->isOwner());
        self::assertFalse($this->user('second@jardins.test')->isOwner());
    }

    #[Test]
    public function a_super_admin_is_never_an_owner(): void
    {
        $this->command->execute(['email' => 'patron@plateforme.test', '--role' => 'super-admin']);

        self::assertFalse($this->user('patron@plateforme.test')->isOwner());
    }

    #[Test]
    public function a_super_admin_is_attached_to_no_association(): void
    {
        $this->command->execute(['email' => 'patron@plateforme.test', '--role' => 'super-admin']);

        $user = $this->user('patron@plateforme.test');
        self::assertTrue($user->hasRole(Role::SUPER_ADMIN));
        self::assertNull($user->getOrganization());
    }

    /**
     * User's own Expression constraint allows this combination — it only guards an
     * admin without an association — so the refusal has to come from the command.
     * Left through, UserTenantResolver would scope the whole platform backoffice to
     * that one association.
     */
    #[Test]
    public function a_super_admin_cannot_be_given_an_association(): void
    {
        OrganizationFactory::createOne(['slug' => 'les-jardins']);
        $this->entityManager()->clear();

        $exitCode = $this->command->execute([
            'email' => 'patron@plateforme.test',
            '--role' => 'super-admin',
            '--organization' => 'les-jardins',
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertCount(0, $this->entityManager()->getRepository(User::class)->findAll());
    }

    #[Test]
    public function an_association_administrator_without_an_association_is_refused(): void
    {
        $exitCode = $this->command->execute(['email' => 'orphelin@les-jardins.test']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('rattaché à une association', $this->display());
        self::assertCount(0, $this->entityManager()->getRepository(User::class)->findAll());
    }

    #[Test]
    public function an_unknown_association_is_refused(): void
    {
        $exitCode = $this->command->execute([
            'email' => 'tresorier@ailleurs.test',
            '--organization' => 'nexiste-pas',
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('nexiste-pas', $this->display());
    }

    #[Test]
    public function an_unknown_role_is_refused(): void
    {
        $exitCode = $this->command->execute(['email' => 'qui@plateforme.test', '--role' => 'sorcier']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('sorcier', $this->display());
    }

    /**
     * SymfonyStyle hard-wraps its blocks to the terminal width, so a message can
     * be split mid-sentence by a newline and a run of padding. Collapse that back
     * before matching, or the assertions would depend on the column the wrap fell.
     */
    private function display(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->command->getDisplay()));
    }

    private function user(string $email): User
    {
        $this->entityManager()->clear();
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);

        return $user;
    }
}
