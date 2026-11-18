<?php

namespace App\Controller\Site;

use App\Security\User;
use App\Service\Security\AccountProfile;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** La préférence du compte prime sur le cookie et les redirections restent internes au site. */
final class ThemeController
{
    #[Route('/theme', name: 'unishare_theme', methods: ['POST'])]
    public function change(
        Request $request,
        Security $security,
        AccountProfile $profile,
        CsrfTokenManagerInterface $csrf,
    ): RedirectResponse {
        $theme = $request->request->getString('theme');
        if (
            !$csrf->isTokenValid(new CsrfToken('theme', $request->request->getString('_csrf_token'))) ||
            !in_array($theme, ['clair', 'sombre'], true)
        ) {
            throw new AccessDeniedHttpException();
        }
        $target = $request->request->getString('target');
        if (
            !str_starts_with($target, '/') ||
            str_starts_with($target, '//') ||
            preg_match('/[\x00-\x20\x7F\\\\]/', $target)
        ) {
            $target = $request->getBaseUrl() . '/';
        }
        $response = new RedirectResponse($target, 303);
        $user = $security->getUser();
        if ($user instanceof User) {
            try {
                $profile->changeTheme($user->getId(), $theme);
            } catch (RetryableException) {
                $request->getSession()->getFlashBag()->add('account_error', 'Le compte est occupé. Réessayez.');

                return $response;
            } catch (\DomainException $error) {
                $request->getSession()->getFlashBag()->add('account_error', $error->getMessage());

                return $response;
            }
        }
        $response->headers->setCookie(
            Cookie::create('unishare_theme', $theme)
                ->withPath($request->getBaseUrl() ?: '/')
                ->withExpires(strtotime('+1 year'))
                ->withSecure($request->isSecure())
                ->withHttpOnly(true)
                ->withSameSite('lax'),
        );

        return $response;
    }
}
