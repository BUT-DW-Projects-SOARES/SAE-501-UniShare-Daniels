<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use App\Service\Notification\NotificationService;

/** Partage la connexion et l'horloge entre les opérations d'un même covoiturage. */
final class RideService
{
    public const ESTIMATED_TRAVEL_MINUTES = RideOffers::ESTIMATED_TRAVEL_MINUTES;

    private readonly RidePresence $presence;
    private readonly RideRules $rules;
    private readonly RideOffers $offers;
    private readonly RideCommunication $messages;
    private readonly RideProposals $proposals;
    private readonly RideReservations $reservations;
    private readonly RideChanges $changes;

    public function __construct(OrmStore $orm, NotificationService $notifications, ?\Closure $clock = null)
    {
        $database = $orm->connection();
        $this->presence = new RidePresence($database);
        $this->rules = new RideRules($database, $clock);
        $transactions = new RideTransaction($orm);
        $this->offers = new RideOffers($database, $this->presence, $this->rules);
        $this->messages = new RideCommunication($orm, $notifications, $transactions, $this->rules);
        $this->proposals = new RideProposals($orm, $notifications, $transactions, $this->rules, $this->presence);
        $this->reservations = new RideReservations($orm, $notifications, $transactions, $this->rules, $this->messages);
        $this->changes = new RideChanges($orm, $notifications, $transactions, $this->rules);
    }

    /** @return array<int, array<string, mixed>> Présences indexées par compte, avec horaires en minutes locales. */
    public function presence(string $date, int $viewer): array
    {
        return $this->presence->presence($date, $viewer);
    }

    /** @return array{morning_gap: int, evening_gap: int, morning_score: int, evening_score: int} */
    public static function compatibility(
        int $ownFirst,
        int $ownLast,
        int $otherFirst,
        int $otherLast,
        int $morningTolerance = CompatibilityScorer::DEFAULT_TOLERANCE,
        int $eveningTolerance = CompatibilityScorer::DEFAULT_TOLERANCE,
    ): array {
        return RidePresence::compatibility(
            $ownFirst,
            $ownLast,
            $otherFirst,
            $otherLast,
            $morningTolerance,
            $eveningTolerance,
        );
    }

    public function week(string $start, string $end, int $viewer, DateTimeImmutable $now): array
    {
        return $this->offers->week($start, $end, $viewer, $now);
    }

    /** @return list<array<string, mixed>> Propositions triées par compatibilité pour le sens concerné. */
    public function offers(
        string $date,
        int $viewer,
        ?array $presence = null,
        ?DateTimeImmutable $now = null,
        ?array $engagedDirections = null,
    ): array {
        return $this->offers->offers($date, $viewer, $presence, $now, $engagedDirections);
    }

    /** @return list<array<string, mixed>> */
    public function myRides(int $userId): array
    {
        $page = $this->personalPage($userId, '', 1);
        return [...$page['active'], ...$page['invitations'], ...$page['history']];
    }

    public function personalPage(int $userId, string $cutoff, mixed $page): array
    {
        return $this->offers->personalPage($userId, $cutoff, $page);
    }

    public function proposalCandidates(
        string $date,
        int $driver,
        array $presence,
        ?DateTimeImmutable $now = null,
    ): array {
        return $this->offers->proposalCandidates($date, $driver, $presence, $now);
    }

    public function proposeAsPassenger(
        int $passenger,
        int $driver,
        string $date,
        string $direction,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): void {
        $this->proposals->proposeAsPassenger(
            $passenger,
            $driver,
            $date,
            $direction,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        );
    }

    public function propose(
        int $userId,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): int {
        return $this->proposals->propose($userId, $date, $direction, $time, $capacity, $invitees, $note, $recipient);
    }

    /** @return array{aller: int, retour: int} */
    public function proposeRoundTrip(
        int $userId,
        string $date,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): array {
        return $this->proposals->proposeRoundTrip(
            $userId,
            $date,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        );
    }

    public function joinProposal(
        int $userId,
        int $tripId,
        string $direction,
        string $comment,
        string $recipient = 'all',
        ?array $expectedTrips = null,
    ): bool {
        return $this->reservations->joinProposal($userId, $tripId, $direction, $comment, $recipient, $expectedTrips);
    }

    public function changeReservation(
        int $userId,
        int $tripId,
        bool $join,
        string $comment = '',
        bool $invitation = false,
        string $recipient = 'all',
    ): bool {
        return $this->reservations->changeReservation($userId, $tripId, $join, $comment, $invitation, $recipient);
    }

    public function contact(int $userId, int $tripId, string $comment, string $recipient = 'all'): void
    {
        $this->messages->contact($userId, $tripId, $comment, $recipient);
    }

    public function edit(
        int $id,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        ?int $driverId = null,
    ): bool {
        return $this->changes->edit($id, $date, $direction, $time, $capacity, $driverId);
    }

    public function cancel(int $userId, int $tripId): bool
    {
        return $this->changes->cancel($userId, $tripId);
    }

    /** @return list<int> */
    public static function participantIds(Connection $db, int $id, int $driver, bool $lock = false): array
    {
        return RideChanges::participantIds($db, $id, $driver, $lock);
    }

    /** @return list<string> */
    public function engagedDirections(
        int $userId,
        string $date,
        ?int $excludeTrip = null,
        ?DateTimeImmutable $now = null,
    ): array {
        return $this->rules->engagedDirections($userId, $date, $excludeTrip, $now);
    }

    public function now(): DateTimeImmutable
    {
        return $this->rules->now();
    }

    public static function departure(string $date, string $time): ?DateTimeImmutable
    {
        return RideRules::departure($date, $time);
    }

    public function isUpcoming(string $date, string $time, ?DateTimeImmutable $now = null): bool
    {
        return $this->rules->isUpcoming($date, $time, $now);
    }
}
