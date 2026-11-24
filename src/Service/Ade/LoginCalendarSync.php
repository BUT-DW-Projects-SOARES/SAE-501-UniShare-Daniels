<?php

namespace App\Service\Ade;

use App\Security\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** Lance la mise à jour ADE après l’envoi de la réponse de connexion. */
final class LoginCalendarSync
{
    private const USER_ATTRIBUTE = '_unishare_ade_refresh_user';

    public function __construct(
        private readonly ScheduledCalendarSync $calendars,
        private readonly LoggerInterface $logger,
    ) {}

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onLogin(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        $user = $event->getUser();
        if (
            $user instanceof User &&
            $request->isMethod('POST') &&
            $request->attributes->get('_route') === 'unishare_login'
        ) {
            $request->attributes->set(self::USER_ATTRIBUTE, $user->getId());
        }
    }

    #[AsEventListener]
    public function onTerminate(TerminateEvent $event): void
    {
        $userId = $event->getRequest()->attributes->get(self::USER_ATTRIBUTE);
        if (!is_int($userId)) {
            return;
        }
        try {
            $this->calendars->syncForUser($userId);
        } catch (\Exception) {
            $this->logger->warning('La synchronisation ADE après connexion sera reprise par la tâche planifiée.');
        }
    }
}
