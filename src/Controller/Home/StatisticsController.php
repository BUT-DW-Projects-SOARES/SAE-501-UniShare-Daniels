<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Common\PageView;
use App\Service\Covoiturage\RideService;
use App\Service\Covoiturage\RideStatistics;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class StatisticsController
{
    #[Route('/statistiques', name: 'unishare_statistics', methods: ['GET'])]
    public function index(
        Request $request,
        Security $security,
        RideService $rides,
        RideStatistics $statistics,
        PageView $view,
    ): Response {
        $user = $security->getUser();
        if (!($user instanceof User)) {
            throw new AccessDeniedHttpException();
        }
        $now = $rides->now();
        $input = $request->query->getString('mois', $now->format('Y-m'));
        // Le format "!Y-m" fixe le jour à 1 pour que le 31 janvier ne décale pas une sélection de février en mars.
        $month = str_contains($input, "\0")
            ? null
            : DateTimeImmutable::createFromFormat('!Y-m', $input, $now->getTimezone());
        if (
            !$month ||
            $month->format('Y-m') !== $input ||
            $month->format('Y') < '1000' ||
            $input > $now->format('Y-m')
        ) {
            $month = $now->modify('first day of this month')->setTime(0, 0);
        }
        $maxMonth = $now->format('Y-m');
        $nextMonth = $month->modify('+1 month')->format('Y-m');
        $nextYear = $month->modify('+1 year')->format('Y-m');
        $scope = $request->query->getString('vue') === 'globale' ? 'globale' : 'moi';
        return $view->render($request, 'trips/statistics', [
            'scope' => $scope,
            'monthNumber' => (int) $month->format('n'),
            'month' => $month->format('Y-m'),
            'monthLabel' => $month->format('m/Y'),
            'year' => $month->format('Y'),
            'maxMonth' => $maxMonth,
            'previousMonth' => $month->modify('-1 month')->format('Y-m'),
            'nextMonth' => $nextMonth <= $maxMonth ? $nextMonth : null,
            'previousYear' => $month->modify('-1 year')->format('Y-m'),
            'nextYear' => $month->format('Y') < $now->format('Y') ? min($maxMonth, $nextYear) : null,
            'stats' => $statistics->report($month, $now, $user->getId(), $scope === 'moi'),
        ]);
    }
}
