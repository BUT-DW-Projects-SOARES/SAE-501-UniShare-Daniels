<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use App\Service\Admin\AdminSettings;
use App\Service\Persistence\OrmStore;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\InvalidDataException;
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

    public function sync(int $userId, string $url): int
    {
        $source = $this->sourceUrl($url);
        $snapshot = $this->claim($userId, $url);
        if ($snapshot === null) {
            throw new \DomainException('Le compte ne permet plus la synchronisation ADE.');
        }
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
    private function claim(int $userId, string $url, ?array $expected = null): ?array
    {
        return $this->orm->transactional(function (Connection $db) use ($userId, $url, $expected): ?array {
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
                        $current['derniere_tentative_le'] > gmdate('Y-m-d H:i:s', time() - 1800)))
            ) {
                return null;
            }
            $values = ['url_ical_chiffree' => $this->encrypt($url), 'derniere_tentative_le' => gmdate('Y-m-d H:i:s')];
            if (!$current) {
                $values['statut_sync'] = 'en_attente';
            }
            $this->orm->save('calendrier_ade', ['utilisateur_id' => $userId], $values);
            return $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id = ?', [$userId]);
        });
    }

    /** Ignore les réponses devenues obsolètes pendant le téléchargement. */
    public function syncExisting(array $snapshot): string
    {
        $url = $this->decrypt($snapshot['url_ical_chiffree']);
        $snapshot = $this->claim((int) $snapshot['utilisateur_id'], $url, $snapshot);
        if ($snapshot === null) {
            return 'ignore';
        }
        $rows = [];
        $status = 'reussi';
        try {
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
        // Sabre peut accepter une fin de fichier sans END:VCALENDAR.
        $contents = preg_replace('/\r?\n[ \t]/', '', $contents);
        if (!preg_match('/\nEND:VCALENDAR[ \t\r\n]*\z/i', $contents)) {
            throw new \UnexpectedValueException();
        }
        $calendar = Reader::read($contents);
        if (!($calendar instanceof VCalendar)) {
            throw new \UnexpectedValueException();
        }

        foreach ($calendar->select('VEVENT') as $event) {
            if (strtoupper((string) ($event->{'RECURRENCE-ID'}['RANGE'] ?? '')) === 'THISANDFUTURE') {
                throw new InvalidDataException('Unsupported recurrence range THISANDFUTURE');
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

        $roomAliases = array_filter(
            array_map(self::normalizeRoom(...), [...self::HAGUENAU_ROOM_ALIASES, ...$additionalRoomAliases]),
            static fn(string $alias): bool => $alias !== '',
        );
        self::normalizeExplicitDates($calendar, $timezone, $utc);
        $rows = [];
        foreach ($calendar->expand($expansionStart, $end, $timezone)->select('VEVENT') as $event) {
            if (
                !isset($event->UID, $event->DTSTART) ||
                (!isset($event->DTEND) && !isset($event->DURATION)) ||
                strtoupper((string) $event->STATUS) === 'CANCELLED' ||
                !$event->DTSTART->hasTime() ||
                !self::isHaguenauLocation((string) $event->LOCATION, $roomAliases)
            ) {
                continue;
            }
            $from = $event->DTSTART->getDateTime($timezone)->setTimezone($timezone);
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

    private static function normalizeExplicitDates(VCalendar $calendar, DateTimeZone $timezone, DateTimeZone $utc): void
    {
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
            $seconds = isset($event->DTEND)
                ? $event->DTEND->getDateTime($timezone)->getTimestamp() - $masterStart->getTimestamp()
                : 0;
            $duration = isset($event->DTEND) ? null : $event->DURATION?->getDateInterval();
            $excluded = $overrides[(string) $event->UID] ?? [];
            foreach ($event->select('EXDATE') as $exception) {
                foreach ($exception->getDateTimes($timezone) as $date) {
                    $excluded[$date->getTimestamp()] = true;
                }
            }

            $instances = [];
            foreach ($event->select('RDATE') as $explicit) {
                if ($explicit instanceof Period) {
                    $zone = isset($explicit['TZID'])
                        ? TimeZoneUtil::getTimeZone((string) $explicit['TZID'], $calendar)
                        : $timezone;
                    foreach ($explicit->getParts() as $part) {
                        [$from, $until] = self::readPeriod($part, $zone);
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

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private static function readPeriod(string $period, DateTimeZone $zone): array
    {
        $parts = explode('/', $period, 2);
        if (count($parts) !== 2) {
            throw new InvalidDataException('Malformed RDATE period');
        }
        [$start, $end] = $parts;
        $from = DateTimeParser::parseDateTime($start, $zone);
        $until = preg_match('/^[+-]?P/', $end)
            ? $from->add(DateTimeParser::parseDuration($end))
            : DateTimeParser::parseDateTime($end, $zone);

        return [$from, $until];
    }

    private function sourceUrl(string $url): string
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
        $projectId = $this->orm->one('parametre', ['cle' => 'ade_project_id'])['valeur'] ?? null;

        return $projectId ? preg_replace('/([?&]projectId=)[^&]*/i', '${1}' . $projectId, $url) : $url;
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
