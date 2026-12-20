<?php

namespace App\Controller\Admin;

use App\Service\Notification\UniShareMailer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
final class AdminController extends AbstractAdminController
{
    #[Route('', name: 'unishare_admin', methods: ['GET'])]
    public function dashboard(Request $request, UniShareMailer $mail): Response
    {
        return $this->render($request, 'index', [
            'counts' => $this->data->dashboard(),
            'mailTransport' => $mail->transport(),
        ]);
    }
}
