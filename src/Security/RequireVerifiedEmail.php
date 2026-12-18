<?php

declare(strict_types=1);

namespace App\Security;

use App\Security\Exception\UnverifiedEmailException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Refuses an SSO login whose email the provider has not verified, on both firewalls.
 *
 * Accounts — back-office and volunteer alike — are found by the email the SSO names, on every
 * login. Self-registration is open on the CDV Ardennes realm, so anybody can create an
 * account there under someone else's address; only `email_verified` says its holder reads
 * that mailbox. Without this check, registering the treasurer's address would open their
 * back office.
 *
 * Strictly `true`: a missing claim is a refusal, not a pass.
 *
 * Global, so it runs on every firewall's dispatcher. Below Symfony's UserProviderListener
 * (2048), which only arms the user loader, and above everything that loads the user
 * (UserCheckerListener, 256): an unverified address is refused before any account is looked
 * up, so the answer says nothing about whether one exists.
 */
final readonly class RequireVerifiedEmail
{
    public const string CLAIM = 'email_verified';

    #[AsEventListener(event: CheckPassportEvent::class, priority: 1024)]
    public function __invoke(CheckPassportEvent $event): void
    {
        $authenticator = $event->getAuthenticator();
        // The profiler wraps every authenticator in debug.
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        if (!$authenticator instanceof OidcLoginAuthenticator) {
            return;
        }

        $badge = $event->getPassport()->getBadge(UserBadge::class);
        $claims = $badge instanceof UserBadge ? $badge->getAttributes() : null;

        if (true !== ($claims[self::CLAIM] ?? null)) {
            throw new UnverifiedEmailException();
        }
    }
}
