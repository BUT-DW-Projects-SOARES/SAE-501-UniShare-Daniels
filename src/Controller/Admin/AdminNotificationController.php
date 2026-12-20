<?php

namespace App\Controller\Admin;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
final class AdminNotificationController extends AbstractAdminController
{
    #[Route('/notifications/nettoyer', name: 'unishare_admin_notifications_clean', methods: ['POST'])]
    public function cleanNotifications(Request $request): Response
    {
        if (!$this->confirmedDeletion($request, 'admin_notifications_clean')) {
            return $this->redirect('unishare_admin_notifications');
        }
        $count = $this->data->cleanNotifications();
        $this->flash($request, 'success', sprintf('%d notifications supprimées.', $count));

        return $this->redirect('unishare_admin_notifications');
    }

    #[Route('/notifications', name: 'unishare_admin_notifications', methods: ['GET'])]
    public function notifications(Request $request): Response
    {
        $types = $this->data->notificationTypes();
        $type = $request->query->getString('type');
        if (!in_array($type, $types, true)) {
            $type = '';
        }
        $status = $request->query->getString('statut');

        return $this->render($request, 'notifications', [
            'types' => $types,
            'type' => $type,
            'status' => $status,
            'listing' => $this->data->notifications($type, $status, $this->page($request)),
        ]);
    }
}
