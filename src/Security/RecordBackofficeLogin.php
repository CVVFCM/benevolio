<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Stamps a back-office account when its holder logs in through the SSO.
 *
 * The first stamp is what ends « Invitation en attente », and from then on the account gets
 * the association's alerts (UserRepository::findActiveOf()). A super-admin acting as the
 * account (`switch_user`) is not a login and does not count.
 */
final readonly class RecordBackofficeLogin
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$user instanceof User) {
            return;
        }

        $user->recordLogin($this->clock->now());
        $this->entityManager->flush();
    }
}
