<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use App\Service\Admin\AdminSettings;
use App\Service\Persistence\OrmStore;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Property\ICalendar\DateTime as CalendarDate;
use Sabre\VObject\Property\ICalendar\Period;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Sabre\VObject\Settings;
use Sabre\VObject\TimeZoneUtil;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Convertit les cours de Haguenau en jours locaux tout en protégeant le lien ADE privé. */
final class CalendarImport
{
    private const HAGUENAU_ROOM_ALIASES = [
        'A2TP02_INFO',
        'B1TD11_6tableaux',
        'A1TP06_INFO',
        'A1TP03_INFO',
        'B1TD09',
        'B1TP03_PROJ',
        'B1TD10',
        'B1TD08',
        'Amphi3',
        'A3TP02_INFO',
        'A3TP01_INFO',
        'Amphi1',
        'B1TD04',
        'A2TP01_INFO',
        'B1TD01_Audio',
        'B1TD05',
        'Amphi Elsa Laugel-Erny (Amphi2)',
        'B1TP05_INFO',
    ];

    public function __construct(
        private readonly OrmStore $orm,
        #[Autowire(env: 'ADE_LINK_KEY')] private readonly string $key,
        private readonly ?HttpClientInterface $client = null,
    ) {}

    public function link(int $userId): string
    {
        $encoded = $this->orm->one('calendrier_ade', ['utilisateur_id' => $userId])['url_ical_chiffree'] ?? null;
        if (!$encoded) {
            return '';
        }
        return $this->decrypt($encoded);
    }

    private function decrypt(string $encoded): string
    {
        $data = base64_decode($encoded, true);
        if ($data === false || strlen($data) < 28) {
            return '';
        }

        return openssl_decrypt(
            substr($data, 28),
            'aes-256-gcm',
            hash('sha256', $this->key, true),
            OPENSSL_RAW_DATA,
            substr($data, 0, 12),
            substr($data, 12, 16),
        ) ?:
            '';
    }

    public function remove(int $userId): void
    {
        $this->orm->transactional(function (Connection $db) use ($userId): void {
            $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]);
            $this->orm->delete('calendrier_ade', ['utilisateur_id' => $userId]);
        });
    }

    public function resourceNumber(int $userId, ?string $profileId): string
    {
        $url = $this->link($userId);
        $query = is_string($url) && $url !== '' ? parse_url($url, PHP_URL_QUERY) : null;
        parse_str(is_string($query) ? $query : '', $params);
        $resource = $params['resources'] ?? $profileId;

        return is_string($resource) && preg_match('/^[1-9][0-9]{0,19}$/D', $resource) === 1 ? $resource : '';
    }

    public function syncResource(int $userId, string $resource): int
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $resource) !== 1) {
            throw new \DomainException('Saisissez le numéro ADE indiqué après « resources= » dans votre export.');
        }
        $project = $this->projectId();
        if ($project === null && AdeProjectApi::academicYear(new DateTimeImmutable()) === '2026-2027') {
            $project = '7';
        }
        if ($project === null) {
            $query = parse_url($this->link($userId), PHP_URL_QUERY);
            parse_str(is_string($query) ? $query : '', $saved);
            $project = $saved['projectId'] ?? null;
        }
        if (!is_string($project) || preg_match('/^[1-9][0-9]{0,19}$/D', $project) !== 1) {
            throw new \DomainException('Le projet ADE de l’année est indisponible. Réessayez plus tard.');
        }

        $url =
            'https://adecons.unistra.fr/jsp/custom/modules/plannings/anonymous_cal.jsp?' .
            http_build_query([
                'resources' => $resource,
                'projectId' => $project,
                'calType' => 'ical',
                'nbWeeks' => 4,
            ]);
        return $this->sync($userId, $url, $resource);
    }

    public function sync(int $userId, string $url, ?string $resource = null): int
    {
        $this->validateUrl($url);
        $snapshot = $this->claim($userId, $url, resource: $resource);
        if ($snapshot === null) {
            throw new \DomainException('Le compte ne permet plus la synchronisation ADE.');
        }
        $source = $this->sourceUrl($url);
        try {
            $rows = $this->download($source);
        } catch (\Throwable) {
            $this->complete($snapshot, [], 'echec');
            throw new \DomainException('Le calendrier ADE est inaccessible ou son export iCal est invalide.');
        }
        if ($this->complete($snapshot, $rows, 'reussi') === 'ignore') {
            throw new \DomainException('Le lien ADE a changé ou une synchronisation plus récente a commencé.');
        }
        return count($rows);
    }

    /** Le nonce distingue les tentatives, y compris celles utilisant le même lien. */
    private function claim(int $userId, ?string $url, ?array $expected = null, ?string $resource = null): ?array
    {
        return $this->orm->transactional(function (Connection $db) use ($userId, $url, $expected, $resource): ?array {
            $user = $db->fetchAssociative(
                'SELECT id, suspendu_le, anonymise_le FROM utilisateur WHERE id = ? FOR UPDATE',
                [$userId],
            );
            if (!$user || $user['suspendu_le'] !== null || $user['anonymise_le'] !== null) {
                return null;
            }
            $current = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id = ? FOR UPDATE', [
                $userId,
            ]);
            if (
                $expected !== null &&
                (!$this->activeUser($userId) ||
                    !$current ||
                    (int) $current['id'] !== (int) $expected['id'] ||
                    $current['url_ical_chiffree'] !== $expected['url_ical_chiffree'] ||
                    ($current['derniere_tentative_le'] !== null &&
                        $current['derniere_tentative_le'] >
                            gmdate('Y-m-d H:i:s', time() - ScheduledCalendarSync::REFRESH_INTERVAL_SECONDS)))
            ) {
                return null;
            }
            $values = ['derniere_tentative_le' => gmdate('Y-m-d H:i:s')];
            if ($url === null) {
                // Un échec de déchiffrement doit laisser le lien récupérable avec la bonne clé.
                $values['statut_sync'] = 'echec';
            } else {
                $values['url_ical_chiffree'] = $this->encrypt($url);
            }
            if (!$current) {
                $values['statut_sync'] = 'en_attente';
            }
            if ($resource !== null) {
                $this->orm->update('utilisateur', ['ade_identifiant' => $resource], ['id' => $userId]);
            }
            $this->orm->save('calendrier_ade', ['utilisateur_id' => $userId], $values);
            return $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id = ?', [$userId]);
        });
    }

    /** Ignore les réponses devenues obsolètes pendant le téléchargement. */
    public function syncExisting(array $snapshot): string
    {
        $url = $this->decrypt($snapshot['url_ical_chiffree']);
        $snapshot = $this->claim((int) $snapshot['utilisateur_id'], $url === '' ? null : $url, $snapshot);
        if ($snapshot === null) {
            return 'ignore';
        }
        if ($url === '') {
            return 'echec';
        }
        $rows = [];
        $status = 'reussi';
        try {
            $this->validateUrl($url);
            $rows = $this->download($this->sourceUrl($url));
        } catch (ConnectionLost $error) {
            throw $error;
        } catch (\Throwable) {
            $status = 'echec';
        }
        return $this->complete($snapshot, $rows, $status, true);
    }

    private function complete(array $snapshot, array $rows, string $status, bool $scheduled = false): string
    {
        return $this->orm->transactional(function (Connection $db) use ($snapshot, $rows, $status, $scheduled): string {
            $user = $db->fetchAssociative(
                'SELECT id, suspendu_le, anonymise_le FROM utilisateur WHERE id = ? FOR UPDATE',
                [$snapshot['utilisateur_id']],
            );
            $current = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE id = ? FOR UPDATE', [$snapshot['id']]);
            if (
                !$user ||
                $user['suspendu_le'] !== null ||
                $user['anonymise_le'] !== null ||
                !$current ||
                $current['url_ical_chiffree'] !== $snapshot['url_ical_chiffree'] ||
                ($scheduled && !$this->activeUser((int) $snapshot['utilisateur_id']))
            ) {
                return 'ignore';
            }
            $values = ['statut_sync' => $status];
            if ($status === 'reussi') {
                $values['derniere_reussite_le'] = gmdate('Y-m-d H:i:s');
            }
            $this->orm->update('calendrier_ade', $values, ['id' => $snapshot['id']]);
            if ($status === 'reussi') {
                $this->orm->delete('creneau_cours', ['calendrier_id' => $snapshot['id']]);
                $this->orm->insertMany(
                    'creneau_cours',
                    array_map(static fn(array $row): array => $row + ['calendrier_id' => $snapshot['id']], $rows),
                );
            }
            return $status;
        });
    }

    private function activeUser(int $id): bool
    {
        return (bool) $this->orm
            ->connection()
            ->fetchOne(
                'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL',
                [$id],
            );
    }

    private function download(string $source): array
    {
        $now = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $client = ($this->client ?? HttpClient::create())->withOptions([
            'max_redirects' => 0,
            'timeout' => 8,
            'max_duration' => 15,
        ]);
        $response = $client->request('GET', $source, ['headers' => ['Accept' => 'text/calendar']]);
        try {
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException();
            }
            $contents = '';
            foreach ($client->stream($response) as $chunk) {
                $contents .= $chunk->getContent();
                if (strlen($contents) > 2_000_000) {
                    throw new \RuntimeException();
                }
            }
            $configured = $this->orm->one('parametre', ['cle' => AdminSettings::ADE_ROOM_ALIASES])['valeur'] ?? '';
            return self::parse(
                $contents,
                $now->modify('-1 month'),
                $now->modify('+6 months'),
                explode("\n", $configured),
            );
        } finally {
            $response->cancel();
        }
    }

    /**
     * @param list<string> $additionalRoomAliases
     * @return list<array{uid_ical: string, identifiant_occurrence: string, date_locale: string, debut_utc: string, fin_utc: string}>
     */
    public static function parse(
        string $contents,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        array $additionalRoomAliases = [],
    ): array {
        $timezone = new DateTimeZone('Europe/Paris');
        $utc = new DateTimeZone('UTC');
        $start = $start->setTimezone($timezone);
        $end = $end->setTimezone($timezone);
        $expansionStart = $start;
        // Sabre accepte une fermeture absente ou ignore le contenu après la première fermeture.
        $contents = preg_replace('/\r?\n[ \t]/', '', $contents);
        if (
            !preg_match('/\nEND:VCALENDAR[ \t\r\n]*\z/i', $contents) ||
            preg_match_all('/^END:VCALENDAR[ \t\r]*$/im', $contents) !== 1
        ) {
            throw new \UnexpectedValueException();
        }
        $calendar = Reader::read($contents);
        if (
            !($calendar instanceof VCalendar) ||
            count($calendar->select('VERSION')) !== 1 ||
            (string) $calendar->VERSION !== '2.0' ||
            count($calendar->select('PRODID')) !== 1 ||
            trim((string) $calendar->PRODID) === ''
        ) {
            throw new \UnexpectedValueException();
        }

        $roomAliases = array_filter(
            array_map(self::normalizeRoom(...), [...self::HAGUENAU_ROOM_ALIASES, ...$additionalRoomAliases]),
            static fn(string $alias): bool => $alias !== '',
        );
        $masterUids = [];
        foreach ($calendar->select('VEVENT') as $event) {
            $uid = (string) $event->UID;
            if (count($event->select('UID')) !== 1 || trim($uid) === '') {
                throw new InvalidDataException('Identifiant iCal manquant, vide ou répété');
            }
            if (!isset($event->{'RECURRENCE-ID'})) {
                if (isset($masterUids[$uid])) {
                    throw new InvalidDataException('Plusieurs événements maîtres portent le même identifiant iCal');
                }
                $masterUids[$uid] = true;
            }
            self::validateEventDates($calendar, $event);
            if (strtoupper((string) ($event->{'RECURRENCE-ID'}['RANGE'] ?? '')) === 'THISANDFUTURE') {
                throw new InvalidDataException('Unsupported recurrence range THISANDFUTURE');
            }
            if (self::isCancelled($event)) {
                if (!isset($event->DTSTART)) {
                    if (!isset($event->{'RECURRENCE-ID'})) {
                        $calendar->remove($event);
                        continue;
                    }
                    // Sabre a besoin d'un début pour supprimer cette occurrence.
                    $cancelledStart = clone $event->{'RECURRENCE-ID'};
                    $cancelledStart->name = 'DTSTART';
                    $event->add($cancelledStart);
                }
            } elseif (self::isHaguenauLocation((string) $event->LOCATION, $roomAliases)) {
                self::validateCourseTimes($event, $timezone);
            }
            if (isset($event->DTSTART, $event->DURATION) && !isset($event->DTEND)) {
                $from = $event->DTSTART->getDateTime($timezone);
                $duration = $event->DURATION->getDateInterval();
                if (isset($event->{'RECURRENCE-ID'}) && $event->DTSTART->hasTime()) {
                    // Sabre préfiltre les exceptions avec la durée du master si DTEND manque.
                    $event->DTEND = $from->add($duration)->setTimezone($utc)->format('Ymd\THis\Z');
                    unset($event->DURATION);
                    continue;
                }
                // L'expansion retire les fuseaux, mais P1D suit le jour civil du départ.
                $event->{'X-UNISHARE-DURATION-TIMEZONE'} = $from->getTimezone()->getName();
                if (!$duration->invert && $duration->d > 0) {
                    // Sabre préfiltre les récurrences avec la durée réelle du premier cours.
                    $expansionStart = min($expansionStart, $start->sub($duration)->modify('-1 day'));
                }
            }
        }

        self::normalizeExplicitDates($calendar, $timezone, $utc, $roomAliases);
        $rows = [];
        foreach ($calendar->expand($expansionStart, $end, $timezone)->select('VEVENT') as $event) {
            if (
                !isset($event->UID, $event->DTSTART) ||
                (!isset($event->DTEND) && !isset($event->DURATION)) ||
                self::isCancelled($event) ||
                !$event->DTSTART->hasTime() ||
                !self::isHaguenauLocation((string) $event->LOCATION, $roomAliases)
            ) {
                continue;
            }
            $from = $event->DTSTART->getDateTime($timezone)->setTimezone($timezone);
            // Sabre laisse les exclusions des événements sans récurrence à l'appelant.
            if (
                !isset($event->{'RECURRENCE-ID'}) &&
                isset(self::excludedDates($event, $timezone)[$from->getTimestamp()])
            ) {
                continue;
            }
            $until = isset($event->DTEND)
                ? $event->DTEND->getDateTime($timezone)->setTimezone($timezone)
                : $from
                    ->setTimezone(new DateTimeZone((string) $event->{'X-UNISHARE-DURATION-TIMEZONE'}))
                    ->add($event->DURATION->getDateInterval())
                    ->setTimezone($timezone);
            if ($until <= $from || $until <= $start || $from >= $end) {
                continue;
            }
            $uid = hash('sha256', (string) $event->UID);
            $occurrence = isset($event->{'RECURRENCE-ID'}) ? (string) $event->{'RECURRENCE-ID'} : $from->format('c');
            // Une nuit peut couvrir deux jours de présence, même lors du changement d'heure.
            for (
                $blockStart = max($from, $start);
                $blockStart < $until && $blockStart < $end;
                $blockStart = $blockEnd
            ) {
                $midnight = $blockStart->modify('tomorrow')->setTime(0, 0);
                $blockEnd = min($midnight, $until, $end);
                $date = $blockStart->format('Y-m-d');
                $identity = hash('sha256', $occurrence . '|' . $date);
                $rows[$uid . $identity] = [
                    'uid_ical' => $uid,
                    'identifiant_occurrence' => $identity,
                    'date_locale' => $date,
                    'debut_utc' => $blockStart->setTimezone($utc)->format('Y-m-d H:i:s'),
                    'fin_utc' => $blockEnd->setTimezone($utc)->format('Y-m-d H:i:s'),
                ];
            }
        }

        return array_values($rows);
    }

    private static function validateEventDates(VCalendar $calendar, VEvent $event): void
    {
        $startDate = $event->DTSTART;
        foreach (['DTSTART', 'DTEND', 'RECURRENCE-ID', 'EXDATE', 'RDATE'] as $name) {
            foreach ($event->select($name) as $property) {
                if (
                    in_array($name, ['EXDATE', 'RDATE'], true) &&
                    $startDate instanceof CalendarDate &&
                    $startDate->hasTime() !==
                        ($property instanceof Period || ($property instanceof CalendarDate && $property->hasTime()))
                ) {
                    throw new InvalidDataException(
                        'Date de répétition ou d’exclusion iCal incompatible avec son début',
                    );
                }
                if (isset($property['TZID'])) {
                    // Un fuseau inconnu ne doit pas hériter du réglage PHP.
                    try {
                        TimeZoneUtil::getTimeZone((string) $property['TZID'], $calendar, true);
                    } catch (\Exception $error) {
                        throw new InvalidDataException('Fuseau iCal inconnu', previous: $error);
                    }
                }
                foreach ($property->getParts() as $value) {
                    if ($property instanceof Period) {
                        [$start, $end] = self::periodParts($value);
                        self::validateCivilDate($start);
                        if (!preg_match('/^[+-]?P/', $end)) {
                            self::validateCivilDate($end);
                        }
                        continue;
                    }
                    self::validateCivilDate($value);
                    if ($property instanceof CalendarDate && $property->hasTime() !== str_contains($value, 'T')) {
                        throw new InvalidDataException('Type de date iCal incohérent');
                    }
                }
            }
        }
        foreach ($event->select('RRULE') as $rule) {
            $parts = $rule->getParts();
            if (isset($parts['UNTIL'])) {
                self::validateCivilDate($parts['UNTIL']);
            }
        }
    }

    private static function validateCivilDate(mixed $value): void
    {
        // Vérifier le jour civil avant que PHP normalise les dates impossibles.
        if (
            !is_string($value) ||
            !preg_match('/\A(\d{4})(\d{2})(\d{2})(?:T(?:[01]\d|2[0-3])[0-5]\d[0-5]\dZ?)?\z/', $value, $date) ||
            !checkdate((int) $date[2], (int) $date[3], (int) $date[1])
        ) {
            throw new InvalidDataException('Date iCal invalide');
        }
    }

    private static function isCancelled(VEvent $event): bool
    {
        return strtoupper((string) $event->STATUS) === 'CANCELLED';
    }

    private static function validateCourseTimes(VEvent $event, DateTimeZone $timezone): void
    {
        $start = $event->DTSTART;
        $end = $event->DTEND;
        $duration = $event->DURATION;
        if (
            !($start instanceof CalendarDate) ||
            count($event->select('DTSTART')) !== 1 ||
            count($start->getParts()) !== 1 ||
            count($event->select('DTEND')) > 1 ||
            count($event->select('DURATION')) > 1 ||
            ($end !== null && $duration !== null)
        ) {
            throw new InvalidDataException('Bornes du cours iCal incohérentes');
        }
        $from = $start->getDateTime($timezone);
        if (
            $end !== null &&
            (!($end instanceof CalendarDate) ||
                count($end->getParts()) !== 1 ||
                $start->hasTime() !== $end->hasTime() ||
                $end->getDateTime($timezone) <= $from)
        ) {
            throw new InvalidDataException('Fin du cours iCal incompatible avec son début');
        }
        if (
            $duration !== null &&
            ((!$start->hasTime() && !preg_match('/^\+?P\d+[DW]$/D', (string) $duration)) ||
                $from->add($duration->getDateInterval()) <= $from)
        ) {
            throw new InvalidDataException('Durée du cours iCal incohérente');
        }
    }

    private static function normalizeExplicitDates(
        VCalendar $calendar,
        DateTimeZone $timezone,
        DateTimeZone $utc,
        array $roomAliases,
    ): void {
        $masters = $overrides = [];
        foreach ($calendar->select('VEVENT') as $event) {
            $uid = (string) $event->UID;
            if (isset($event->{'RECURRENCE-ID'})) {
                $id = $event->{'RECURRENCE-ID'}->getDateTime($timezone)->getTimestamp();
                $overrides[$uid][$id] = true;
            } elseif (isset($event->DTSTART, $event->RDATE) && $event->DTSTART->hasTime()) {
                $masters[] = $event;
            }
        }
        foreach ($masters as $event) {
            $masterStart = $event->DTSTART->getDateTime($timezone);
            $checkPeriods =
                !self::isCancelled($event) && self::isHaguenauLocation((string) $event->LOCATION, $roomAliases);
            $seconds = isset($event->DTEND)
                ? $event->DTEND->getDateTime($timezone)->getTimestamp() - $masterStart->getTimestamp()
                : 0;
            $duration = isset($event->DTEND) ? null : $event->DURATION?->getDateInterval();
            $excluded = ($overrides[(string) $event->UID] ?? []) + self::excludedDates($event, $timezone);

            $instances = [];
            foreach ($event->select('RDATE') as $explicit) {
                if ($explicit instanceof Period) {
                    $zone = isset($explicit['TZID'])
                        ? TimeZoneUtil::getTimeZone((string) $explicit['TZID'], $calendar)
                        : $timezone;
                    foreach ($explicit->getParts() as $part) {
                        [$from, $until] = self::readPeriod($part, $zone);
                        if ($checkPeriods && $until <= $from) {
                            throw new InvalidDataException('Fin de la période iCal incompatible avec son début');
                        }
                        $instances[$from->getTimestamp()] = [$from, $until];
                    }
                    continue;
                }
                foreach ($explicit->getDateTimes($timezone) as $from) {
                    $until =
                        $duration === null
                            ? $from->setTimestamp($from->getTimestamp() + $seconds)
                            : $from->setTimezone($masterStart->getTimezone())->add($duration);
                    $instances[$from->getTimestamp()] ??= [$from, $until];
                }
            }

            // Sabre privilégie RDATE. Les exceptions explicites complètent la règle avec leur propre durée.
            unset($event->RDATE);
            $event->RRULE ??= 'FREQ=DAILY;COUNT=1';
            $instances = array_diff_key($instances, $excluded);
            if (Settings::$maxRecurrences !== -1 && count($instances) > Settings::$maxRecurrences) {
                throw new MaxInstancesExceededException(
                    'Recurring events are only allowed to generate ' . Settings::$maxRecurrences,
                );
            }
            foreach ($instances as [$from, $until]) {
                $start = $from->setTimezone($utc)->format('Ymd\THis\Z');
                $calendar->add(
                    'VEVENT',
                    [
                        'UID' => (string) $event->UID,
                        'RECURRENCE-ID' => $start,
                        'DTSTART' => $start,
                        'DTEND' => $until->setTimezone($utc)->format('Ymd\THis\Z'),
                        'LOCATION' => (string) $event->LOCATION,
                        'STATUS' => (string) $event->STATUS,
                    ],
                    false,
                );
            }
        }
    }

    /** @return array<int, true> */
    private static function excludedDates(VEvent $event, DateTimeZone $timezone): array
    {
        $excluded = [];
        foreach ($event->select('EXDATE') as $exception) {
            foreach ($exception->getDateTimes($timezone) as $date) {
                $excluded[$date->getTimestamp()] = true;
            }
        }

        return $excluded;
    }

    /** @return array{string, string} */
    private static function periodParts(string $period): array
    {
        $parts = explode('/', $period, 2);
        if (count($parts) !== 2) {
            throw new InvalidDataException('Malformed RDATE period');
        }
        return $parts;
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private static function readPeriod(string $period, DateTimeZone $zone): array
    {
        [$start, $end] = self::periodParts($period);
        $from = DateTimeParser::parseDateTime($start, $zone);
        $until = preg_match('/^[+-]?P/', $end)
            ? $from->add(DateTimeParser::parseDuration($end))
            : DateTimeParser::parseDateTime($end, $zone);

        return [$from, $until];
    }

    private function validateUrl(string $url): void
    {
        $parts = parse_url($url);
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            strlen($url) > 2048 ||
            !$parts ||
            strtolower($parts['host'] ?? '') !== 'adecons.unistra.fr' ||
            ($parts['scheme'] ?? '') !== 'https' ||
            ($parts['port'] ?? 443) !== 443 ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['fragment'])
        ) {
            throw new \DomainException('Utilisez un lien d’export iCal HTTPS d’ADE Unistra.');
        }
    }

    private function sourceUrl(string $url): string
    {
        $parts = explode('?', $url, 2);
        if (count($parts) < 2) {
            return $url;
        }
        $projectId = $this->projectId();
        if ($projectId === null) {
            return $url;
        }

        $query = preg_replace_callback(
            '/(^|&)([^=&]+)=[^&]*/',
            static fn(array $match): string => strcasecmp(rawurldecode($match[2]), 'projectId') === 0
                ? $match[1] . 'projectId=' . $projectId
                : $match[0],
            $parts[1],
        );
        return $parts[0] . '?' . $query;
    }

    private function projectId(): ?string
    {
        $id = $this->orm->one('parametre', ['cle' => ScheduledCalendarSync::PROJECT_ID_SETTING])['valeur'] ?? null;
        return is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1 ? $id : null;
    }

    private static function isHaguenauLocation(string $location, array $roomAliases): bool
    {
        if (preg_match('/\bhaguenau\b|\biut\s+hag\b/iu', $location)) {
            return true;
        }

        $rooms = preg_split('/[,;]/u', $location);
        foreach ($rooms as $room) {
            if (preg_match('/^\s*(?:(?:campus|site)\s+(?:de\s+)?)?strasbourg\s*$/iu', $room)) {
                return false;
            }
        }
        foreach ($rooms as $room) {
            if (in_array(self::normalizeRoom($room), $roomAliases, true)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeRoom(string $room): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', $room));
    }

    private function encrypt(string $url): string
    {
        // Un nonce distinct évite de réutiliser le flux de chiffrement entre deux liens.
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $url,
            'aes-256-gcm',
            hash('sha256', $this->key, true),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
        );
        if ($cipher === false) {
            throw new \RuntimeException('Le lien ADE n’a pas pu être protégé.');
        }
        return base64_encode($nonce . $tag . $cipher);
    }
}
