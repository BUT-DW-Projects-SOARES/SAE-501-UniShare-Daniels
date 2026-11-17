<?php

namespace App\Twig;

use App\Security\User;
use App\Service\Notification\NotificationService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Calcule le compteur du titulaire sans partager son état avec les autres sessions. */
final class NotificationBadgeExtension extends AbstractExtension
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** @return list<\Twig\TwigFunction> */
    public function getFunctions(): array
    {
        return [new TwigFunction('notification_badge', [$this, 'countUnread'])];
    }

    public function countUnread(?User $user): int
    {
        return $user === null ? 0 : $this->notifications->countUnread($user->getId());
    }
}
