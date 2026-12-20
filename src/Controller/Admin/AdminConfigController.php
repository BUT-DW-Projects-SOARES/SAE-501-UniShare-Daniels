<?php

namespace App\Controller\Admin;

use App\Security\User;
use App\Command\SeedDemoCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminSettings;
use App\Service\Ade\AdeProjectApi;
use App\Service\Notification\UniShareMailer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
final class AdminConfigController extends AbstractAdminController
{
    #[Route('/configuration', name: 'unishare_admin_config', methods: ['GET'])]
    public function config(
        Request $request,
        UniShareMailer $mail,
        AdminSettings $settings,
        SeedDemoCommand $demo,
        AdeProjectApi $ade,
    ): Response {
        return $this->render($request, 'config', [
            'adeProjectApiConfigured' => $ade->isConfigured(),
            'mailFrom' => $mail->sender(),
            'mailTransport' => $mail->transport(),
            'settings' => $settings->values(),
            'examplesAvailable' => $demo->isAvailable(),
            'examplesEnabled' => $demo->isAvailable() && $this->data->examplesEnabled(),
        ]);
    }

    #[Route('/configuration/exemples', name: 'unishare_admin_examples', methods: ['POST'])]
    public function examples(Request $request, SeedDemoCommand $demo): Response
    {
        if (!$demo->isAvailable()) {
            throw new NotFoundHttpException();
        }
        $this->checkToken($request, 'admin_examples');
        $action = $request->request->getString('action');
        if (!in_array($action, ['enable', 'disable'], true)) {
            throw new BadRequestHttpException('Action inconnue.');
        }
        $enable = $action === 'enable';
        $options = ['--toggle-accounts' => true] + ($enable ? [] : ['--clear' => true]);
        $result = $demo->run(new ArrayInput($options), new BufferedOutput());
        $this->flash(
            $request,
            $result === 0 ? 'success' : 'error',
            $result === 0
                ? ($enable
                    ? 'Les exemples sont activés.'
                    : 'Les exemples ont été supprimés.')
                : 'Impossible de modifier les exemples.',
        );

        return $this->redirect('unishare_admin_config');
    }

    #[Route(
        '/configuration/reglages/{section}',
        name: 'unishare_admin_settings_save',
        requirements: ['section' => 'general|security|mail|appearance'],
        methods: ['POST'],
    )]
    public function saveSettings(Request $request, string $section, AdminSettings $settings): Response
    {
        $this->checkToken($request, 'admin_settings_' . $section);
        $keys = match ($section) {
            'general' => ['platform_name'],
            'security' => [
                'password_min_length',
                'default_register_role',
                'validation_delai_jours',
                'validation_renvoi_cooldown',
            ],
            'mail' => [
                'mail_from',
                'mail_host',
                'mail_port',
                'mail_user',
                'mail_password',
                'mail_accueil',
                'mail_signature',
            ],
            'appearance' => ['mail_couleur', 'mail_logo'],
        };
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $request->request->getString($key);
        }
        if ($section === 'appearance' && $request->request->getString('action') === 'reset') {
            $values = ['mail_couleur' => '#22398E', 'mail_logo' => ''];
        }
        try {
            $settings->save($values);
            $this->flash($request, 'success', 'Les réglages ont été enregistrés.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_config');
    }

    #[Route('/configuration/email', name: 'unishare_admin_mail_save', methods: ['POST'])]
    public function saveMail(Request $request, UniShareMailer $mail): Response
    {
        $this->checkToken($request, 'admin_mail');
        try {
            $mail->changeSender(trim($request->request->getString('mail_from')));
            $this->flash($request, 'success', 'Expéditeur enregistré.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_config');
    }

    #[Route('/configuration/email/test', name: 'unishare_admin_mail_test', methods: ['POST'])]
    public function testMail(Request $request, UniShareMailer $mail): Response
    {
        $this->checkToken($request, 'admin_mail_test');
        $actor = $this->security->getUser();
        if (!($actor instanceof User)) {
            throw new AccessDeniedHttpException();
        }
        if (User::isDemoAddress(mb_strtolower(trim($actor->getUserIdentifier())))) {
            $this->flash($request, 'error', 'Cette adresse de démonstration ne reçoit pas de courriels de test.');
        } elseif ($mail->transport() === 'null') {
            $this->flash($request, 'error', 'Le transport e-mail est désactivé dans cet environnement.');
        } elseif (
            $mail->send(
                $actor->getUserIdentifier(),
                'Test e-mail UniShare',
                'Le SMTP UniShare a pris en charge ce message.',
            )
        ) {
            $this->flash($request, 'success', 'Le courriel de test a été remis au transport.');
        } else {
            $this->flash($request, 'error', 'Le courriel de test a échoué. Vérifiez la configuration SMTP.');
        }

        return $this->redirect('unishare_admin_config');
    }
}
