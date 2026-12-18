<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Sessions, and the SSO sessions Keycloak ended, are kept in PostgreSQL (#65): on the pod's
 * disk a deployment would log everyone out, or — worse, had only the sessions moved — forget
 * that a session had ended and let it back in.
 *
 * The test environment's session storage is a mock, so the handler is asserted as wired
 * rather than exercised; tests/Security/OidcBackChannelLogoutTest writes the ended sessions
 * to the database for real.
 */
final class SessionStorageTest extends KernelTestCase
{
    #[Test]
    public function sessions_are_handled_by_the_database(): void
    {
        // By class name: PHPStan reads the container and would call an instanceof check certain,
        // which is the very configuration this test exists to hold in place.
        self::assertSame(PdoSessionHandler::class, get_debug_type(self::getContainer()->get('session.handler')));
    }

    #[Test]
    public function the_ended_sso_sessions_are_in_the_database(): void
    {
        // Wrapped by the profiler, as every pool is in debug.
        $pool = self::getContainer()->get('cache.oidc_ended_sessions')->getPool();

        self::assertSame(DoctrineDbalAdapter::class, get_debug_type($pool));
    }
}
