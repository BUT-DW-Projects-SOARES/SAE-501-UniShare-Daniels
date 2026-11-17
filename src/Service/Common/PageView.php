<?php

namespace App\Service\Common;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/** Injecte les réglages communs sans mettre les pages authentifiées dans un cache partagé. */
final class PageView
{
    public function __construct(
        private readonly Environment $twig,
        private readonly Security $security,
        private readonly ?AdminSettings $settings = null,
    ) {}

    /** @param array<string, mixed> $context */
    public function render(Request $request, string $template, array $context = []): Response
    {
        $user = $this->security->getUser();
        $signedIn = $user instanceof User;
        $theme = $signedIn ? $user->getThemePreference() : null;
        $theme ??= $request->cookies->get('unishare_theme');
        $theme = in_array($theme, ['clair', 'sombre'], true) ? $theme : 'clair';
        $response = new Response(
            $this->twig->render(
                $template . '.html.twig',
                [
                    'signedIn' => $signedIn,
                    'platformName' => $this->settings?->text('platform_name') ?? 'UniShare',
                    'platformTheme' => $theme,
                    'platformColor' => $this->settings?->text('mail_couleur') ?? '#22398E',
                    'passwordMinimum' => $this->settings?->integer('password_min_length', 12) ?? 12,
                    'accountName' => $signedIn ? $user->getFullName() : null,
                ] + $context,
            ),
        );
        if ($signedIn) {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        }

        return $response;
    }
}
