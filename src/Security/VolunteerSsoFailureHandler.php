<?php

declare(strict_types=1);

namespace App\Security;

use App\Controller\Volunteer\LinkCheckController;
use App\Security\Exception\UnknownVolunteerException;
use App\Security\Exception\UnverifiedEmailException;
use App\Tenant\UrlPrefixTenantResolver;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

use function is_string;

/**
 * Where a volunteer's SSO login goes when it does not log anyone in.
 *
 * - **An address that is no volunteer here yet** is proven, not refused: it is remembered in
 *   the session exactly as a first mailed link remembers it, with the name the provider
 *   gave, and « Mon profil » creates the Person — App\Controller\Volunteer\ProfileController.
 * - **Anything else** — an unverified address, a cancelled login, an expired attempt — goes
 *   back to « Se connecter » with a message. The mailed link is still offered there.
 */
final readonly class VolunteerSsoFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $slug = $request->attributes->get(UrlPrefixTenantResolver::ROUTE_ATTRIBUTE);

        if (!is_string($slug)) {
            throw new NotFoundHttpException();
        }

        if ($exception instanceof UnknownVolunteerException) {
            $request->getSession()->set(LinkCheckController::PROVEN_EMAIL, [
                'organization' => $exception->organization->getId()->toRfc4122(),
                'email' => $exception->email->value,
                // The SSO keeps the volunteer logged in on its side; nothing to remember here.
                'rememberMe' => false,
                'firstName' => $exception->firstName,
                'lastName' => $exception->lastName,
            ]);

            return new RedirectResponse($this->urlGenerator->generate('volunteer_profile', ['organizationSlug' => $slug]));
        }

        $this->flash($request, $exception instanceof UnverifiedEmailException
            ? 'Votre adresse n\'est pas encore vérifiée par CDV Ardennes. Ouvrez le lien de vérification qu\'ils vous ont envoyé, puis réessayez, ou recevez un lien de connexion par e-mail ci-dessous.'
            : 'La connexion avec votre compte CDV Ardennes n\'a pas abouti. Réessayez, ou recevez un lien de connexion par e-mail ci-dessous.');

        return new RedirectResponse($this->urlGenerator->generate('volunteer_login', ['organizationSlug' => $slug]));
    }

    private function flash(Request $request, string $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }
    }
}
