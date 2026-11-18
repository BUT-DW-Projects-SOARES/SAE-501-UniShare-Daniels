<?php

namespace App\Controller\Security;

use App\Service\Common\PageView;
use App\Service\Admin\AdminSettings;
use App\Service\Security\RegistrationService;
use App\Service\Security\PasswordReset;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/** Sépare confirmation du courriel et approbation administrative avant l’ouverture du compte. */
final class SecurityController
{
    public function __construct(
        private readonly PageView $view,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly AdminSettings $settings,
    ) {}

    #[Route('/connexion', name: 'unishare_login', methods: ['GET', 'POST'])]
    public function login(Request $request, AuthenticationUtils $authentication): Response
    {
        if ($this->security->getUser() !== null) {
            return $this->redirect('unishare_calendar');
        }

        return $this->render($request, 'security/login', [
            'loginError' => $authentication->getLastAuthenticationError() !== null,
            'lastEmail' => $authentication->getLastUsername(),
        ]);
    }

    #[Route('/inscription', name: 'unishare_register', methods: ['GET', 'POST'])]
    public function register(Request $request, RegistrationService $registration): Response
    {
        if ($this->security->getUser() !== null) {
            return $this->redirect('unishare_calendar');
        }

        $firstName = $lastName = $email = $adeIdentifier = '';
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request, 'register');
            $firstName = trim($request->request->getString('first_name'));
            $lastName = trim($request->request->getString('last_name'));
            $adeIdentifier = trim($request->request->getString('ade_identifier'));
            $email = $this->email($request);
            $password = $request->request->getString('password');

            if (!$this->isValidName($firstName) || !$this->isValidName($lastName)) {
                $error = 'Saisissez un prénom et un nom de 100 caractères maximum.';
            } elseif (!$this->isValidName($adeIdentifier)) {
                $error = 'Saisissez votre identifiant ADE (100 caractères maximum).';
            } elseif (!$this->isValidEmail($email)) {
                $error = 'Saisissez une adresse e-mail valide.';
            } elseif (!$this->isValidPassword($password)) {
                $error = sprintf(
                    'Choisissez un mot de passe d’au moins %d caractères et de 72 octets au maximum.',
                    $this->settings->integer('password_min_length', 12),
                );
            } else {
                try {
                    $registration->register($email, $firstName, $lastName, $adeIdentifier, $password);
                } catch (RetryableException) {
                    // La réponse publique reste identique quelle que soit l'adresse.
                }
                $request->getSession()->getFlashBag()->add('registration_submitted', true);

                return $this->redirect('unishare_registration_pending', Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render(
            $request,
            'security/register',
            compact('firstName', 'lastName', 'email', 'adeIdentifier', 'error'),
        );
    }

    #[Route('/attente-validation', name: 'unishare_registration_pending', methods: ['GET', 'POST'])]
    public function pending(Request $request, RegistrationService $registration): Response
    {
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request, 'resend_validation');
            $email = $this->email($request);
            if (!$this->isValidEmail($email)) {
                $error = 'Saisissez une adresse e-mail valide.';
            } else {
                try {
                    $registration->resend($email);
                } catch (RetryableException) {
                    // La réponse publique reste identique quelle que soit l'adresse.
                }
                $request->getSession()->getFlashBag()->add('registration_submitted', true);

                return $this->redirect('unishare_registration_pending', Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render($request, 'security/registration_pending', [
            'error' => $error,
            'submitted' => $request->getSession()->getFlashBag()->get('registration_submitted') !== [],
        ]);
    }

    #[Route(
        '/validation/{token}',
        name: 'unishare_verify_email',
        requirements: ['token' => '[a-f0-9]{64}'],
        methods: ['GET', 'POST'],
    )]
    public function verifyEmail(Request $request, RegistrationService $registration, string $token): Response
    {
        $verified = $error = false;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request, 'verify_email_' . $token);
            $password = $request->request->getString('password');
            $confirmation = $request->request->getString('password_confirmation');
            try {
                $verified =
                    $password === $confirmation &&
                    $this->isValidPassword($password) &&
                    $registration->verify($token, $password);
                $error = !$verified;
            } catch (RetryableException) {
                $request->getSession()->getFlashBag()->add('error', 'Réessayez dans un instant.');
            }
        }

        $response = $this->render($request, 'security/verify_email', compact('verified', 'error', 'token'));
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[Route('/mot-de-passe-oublie', name: 'unishare_password_forgotten', methods: ['GET', 'POST'])]
    public function forgottenPassword(Request $request, PasswordReset $reset): Response
    {
        $submitted = $request->isMethod('POST');
        if ($submitted) {
            $this->checkCsrf($request, 'forgotten_password');
            $email = $this->email($request);
            if ($this->isValidEmail($email)) {
                try {
                    $reset->requestForEmail($email);
                } catch (RetryableException) {
                    // La réponse publique reste identique quelle que soit l'adresse.
                }
            }
        }

        return $this->render($request, 'security/reset_password', [
            'token' => null,
            'submitted' => $submitted,
            'changed' => false,
        ]);
    }

    #[Route(
        '/reset-mot-de-passe/{token}',
        name: 'unishare_password_reset',
        requirements: ['token' => '[a-f0-9]{64}'],
        methods: ['GET', 'POST'],
    )]
    public function resetPassword(Request $request, PasswordReset $reset, string $token): Response
    {
        $submitted = $request->isMethod('POST');
        $changed = false;
        if ($submitted) {
            $this->checkCsrf($request, 'reset_password_' . $token);
            $password = $request->request->getString('password');
            try {
                $changed =
                    $password === $request->request->getString('password_confirmation') &&
                    $this->isValidPassword($password) &&
                    $reset->reset($token, $password);
            } catch (RetryableException) {
                $submitted = false;
                $request->getSession()->getFlashBag()->add('error', 'Réessayez dans un instant.');
            }
        }

        $response = $this->render($request, 'security/reset_password', compact('token', 'submitted', 'changed'));
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[Route('/deconnexion', name: 'unishare_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Symfony Security intercepte la déconnexion.');
    }

    private function checkCsrf(Request $request, string $intent): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($intent, $request->request->getString('_csrf_token')))) {
            throw new AccessDeniedHttpException();
        }
    }

    private function email(Request $request): string
    {
        return mb_strtolower(trim($request->request->getString('email')));
    }

    private function isValidEmail(string $value): bool
    {
        return strlen($value) <= 180 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function isValidPassword(#[\SensitiveParameter] string $value): bool
    {
        return mb_strlen($value) >= $this->settings->integer('password_min_length', 12) &&
            strlen($value) <= 72 &&
            !str_contains($value, "\0");
    }

    private function isValidName(string $value): bool
    {
        return $value !== '' && mb_strlen($value) <= 100 && preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 0;
    }

    private function render(Request $request, string $template, array $context): Response
    {
        $response = $this->view->render($request, $template, $context);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function redirect(string $route, int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route), $status);
    }
}
