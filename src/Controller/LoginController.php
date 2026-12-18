<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\AnotherAccountPrompt;
use App\Security\Exception\NoBackofficeAccountException;
use App\Security\Exception\UnverifiedEmailException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;

/**
 * The back office's login page: where a refused SSO login lands.
 *
 * Nobody needs it to log in — an anonymous /admin goes straight to Keycloak — but a login
 * Keycloak accepted can still be refused here: an address the realm has not verified, or one
 * no account has. The page says which, offers to retry, and offers « Utiliser un autre
 * compte », which makes Keycloak ask again instead of answering from its open session
 * (App\Security\AnotherAccountPrompt). Reached without an error, it is one button.
 *
 * Does not extend AbstractController, per the project convention: collaborators
 * come in through the constructor.
 */
#[Route(path: '/login', name: 'login', methods: [Request::METHOD_GET])]
final readonly class LoginController
{
    public function __construct(
        private Environment $twig,
        private AuthenticationUtils $authenticationUtils,
    ) {
    }

    public function __invoke(): Response
    {
        $error = $this->authenticationUtils->getLastAuthenticationError();

        $refusal = match (true) {
            null === $error => null,
            $error instanceof UnverifiedEmailException => 'unverified',
            $error instanceof NoBackofficeAccountException => 'no_account',
            default => 'failed',
        };

        return new Response(
            $this->twig->render('security/login.html.twig', [
                'refusal' => $refusal,
                'another_account' => AnotherAccountPrompt::QUERY_PARAMETER,
            ]),
            // 401 on a refused login, so the status tells the truth. There is no
            // AbstractController to do this for us.
            null === $error ? Response::HTTP_OK : Response::HTTP_UNAUTHORIZED,
        );
    }
}
