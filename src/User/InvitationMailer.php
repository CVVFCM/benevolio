<?php

declare(strict_types=1);

namespace App\User;

use App\Demo\DemoAssociation;
use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function sprintf;

/**
 * Tells someone a back-office account was opened for them.
 *
 * The mail carries no credential: everyone logs in through the CDV Ardennes SSO, and the
 * account is found by its email. So it says which address the account is under — the one
 * their CDV Ardennes account must use, verified — and links to the back office, which sends
 * them to Keycloak. Someone without a CDV Ardennes account creates one there.
 *
 * « Renvoyer l'invitation » sends the same mail again, while nobody has logged in.
 */
final readonly class InvitationMailer
{
    /** The From display name when there is no association to send on behalf of. */
    private const string PLATFORM_NAME = 'Benevolio';

    public function __construct(
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private DemoAssociation $demo,
        #[Autowire('%app.mail_from%')]
        private string $from,
    ) {
    }

    public function sendInvitation(User $user): void
    {
        // The demo sends no mail: App\Demo\DemoAssociation. Its login is public, so an
        // invitation would mail any address a visitor typed, from our verified sender.
        if ($this->demo->is($user->getOrganization())) {
            return;
        }

        $senderName = $user->getOrganization()?->getName() ?? self::PLATFORM_NAME;

        $email = new TemplatedEmail()
            // Same convention as DeclarationConfirmationMailer: the platform's own
            // verified address, with the association's name for display.
            ->from(new Address($this->from, $senderName))
            ->to(new Address($user->getEmail()))
            ->subject(sprintf('Votre accès à l\'administration · %s', $senderName))
            ->htmlTemplate('emails/invitation.html.twig')
            ->textTemplate('emails/invitation.txt.twig')
            ->context([
                'user' => $user,
                'organization' => $user->getOrganization(),
                'senderName' => $senderName,
                'loginUrl' => $this->urlGenerator->generate('backoffice', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);

        $this->mailer->send($email);
    }
}
