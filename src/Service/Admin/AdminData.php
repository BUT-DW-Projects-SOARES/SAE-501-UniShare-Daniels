<?php

namespace App\Service\Admin;

/** Conserve l'interface des contrôleurs pendant la délégation par domaine. */
final class AdminData
{
    public function __construct(
        private readonly AdminDashboardService $dashboardService,
        private readonly AdminUserService $usersService,
        private readonly AdminTripService $tripsService,
        private readonly AdminNotificationService $notificationsService,
    ) {}

    public function dashboard(): array
    {
        return $this->dashboardService->dashboard();
    }

    public function examplesEnabled(): bool
    {
        return $this->dashboardService->examplesEnabled();
    }

    public function users(string $query, string $status, int $page, bool $demoSection = false): array
    {
        $demo = $demoSection ? true : ($this->examplesEnabled() ? null : false);

        return $this->usersService->users($query, $status, $page, $demo);
    }

    public function userCalendar(int $id, int $page): ?array
    {
        return $this->usersService->userCalendar($id, $page);
    }

    public function changeUser(int $actorId, int $id, string $action): bool
    {
        return $this->usersService->changeUser($actorId, $id, $action);
    }

    public function trips(string $date, string $direction, string $status, int $page): array
    {
        return $this->tripsService->trips($date, $direction, $status, $page);
    }

    public function crew(int $id): ?array
    {
        return $this->tripsService->crew($id);
    }

    public function cleanTripHistory(): void
    {
        $this->tripsService->cleanHistory();
    }

    public function deleteAllTrips(): int
    {
        return $this->tripsService->deleteAllTrips();
    }

    public function cancelTrip(int $id): bool
    {
        return $this->tripsService->cancelTrip($id);
    }

    public function editTrip(int $id, string $date, string $direction, string $time, int $capacity): bool
    {
        return $this->tripsService->editTrip($id, $date, $direction, $time, $capacity);
    }

    public function deleteTrip(int $id): void
    {
        $this->tripsService->deleteTrip($id);
    }

    public function notifications(string $type, string $status, int $page): array
    {
        return $this->notificationsService->notifications($type, $status, $page);
    }

    public function cleanNotifications(): int
    {
        return $this->notificationsService->cleanNotifications();
    }

    public function notificationTypes(): array
    {
        return $this->notificationsService->notificationTypes();
    }
}
