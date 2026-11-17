<?php

namespace App\Twig;

use App\Security\User;
use App\Service\Notification\NotificationService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class NotificationBadgeExtension extends AbstractExtension
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('notification_badge', [$this, 'countUnread'])];
    }

    public function countUnread(?User $user): int
    {
        return $user === null ? 0 : $this->notifications->countUnread($user->getId());
    }
}
