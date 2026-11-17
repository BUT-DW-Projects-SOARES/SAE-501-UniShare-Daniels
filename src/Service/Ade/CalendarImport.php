<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;

/** Convertit les cours de Haguenau en jours locaux tout en protégeant le lien ADE privé. */
final class CalendarImport
{
    public function __construct(
        private readonly Connection $database,
        #[Autowire(env: 'ADE_LINK_KEY')] private readonly string $key,
    ) {}

    public function link(int $userId): string
    {
        $encoded = $this->database->fetchOne('SELECT url_ical_chiffree FROM calendrier_ade WHERE utilisateur_id = ?', [
            $userId,
        ]);
        if (!$encoded) {
            return '';
        }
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
        $this->database->delete('calendrier_ade', ['utilisateur_id' => $userId]);
    }

    public function sync(int $userId, string $url): int
    {
        $source = $this->sourceUrl($url);
        $now = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        try {
            $client = HttpClient::create(['max_redirects' => 0, 'timeout' => 8, 'max_duration' => 15]);
            $response = $client->request('GET', $source, ['headers' => ['Accept' => 'text/calendar']]);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException();
            }
            $contents = '';
            foreach ($client->stream($response) as $chunk) {
                $contents .= $chunk->getContent();
                if (strlen($contents) > 2_000_000) {
                    $response->cancel();
                    throw new \RuntimeException();
                }
            }
            $rows = self::parse($contents, $now->modify('-1 month'), $now->modify('+6 months'));
        } catch (\Throwable) {
            $this->saveStatus($userId, $url, 'echec');
            throw new \DomainException('Le calendrier ADE est inaccessible ou son export iCal est invalide.');
        }

        // Un import invalide doit conserver les derniers créneaux utilisables.
        $this->database->transactional(function (Connection $db) use ($userId, $url, $rows): void {
            $this->saveStatus($userId, $url, 'reussi');
            $calendar = $db->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [$userId]);
            $db->delete('creneau_cours', ['calendrier_id' => $calendar]);
            foreach ($rows as $row) {
                $db->insert('creneau_cours', $row + ['calendrier_id' => $calendar]);
            }
        });

        return count($rows);
    }

    /** @return list<array{uid_ical: string, identifiant_occurrence: string, date_locale: string, debut_utc: string, fin_utc: string}> */
    public static function parse(string $contents, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $timezone = new DateTimeZone('Europe/Paris');
        $utc = new DateTimeZone('UTC');
        $calendar = Reader::read($contents);
        if (!($calendar instanceof VCalendar)) {
            throw new \UnexpectedValueException();
        }

        $rows = [];
        foreach ($calendar->expand($start, $end, $timezone)->select('VEVENT') as $event) {
            if (
                !isset($event->UID, $event->DTSTART, $event->DTEND) ||
                strtoupper((string) $event->STATUS) === 'CANCELLED' ||
                !$event->DTSTART->hasTime() ||
                !self::isHaguenauLocation((string) $event->LOCATION)
            ) {
                continue;
            }
            $from = $event->DTSTART->getDateTime($timezone)->setTimezone($timezone);
            $until = $event->DTEND->getDateTime($timezone)->setTimezone($timezone);
            if ($until <= $from || $from < $start || $from >= $end) {
                continue;
            }
            $uid = hash('sha256', (string) $event->UID);
            $occurrence = isset($event->{'RECURRENCE-ID'}) ? (string) $event->{'RECURRENCE-ID'} : $from->format('c');
            // Une nuit peut couvrir deux jours de présence, même lors du changement d'heure.
            for ($blockStart = $from; $blockStart < $until && $blockStart < $end; $blockStart = $blockEnd) {
                $midnight = $blockStart->modify('tomorrow')->setTime(0, 0);
                $blockEnd = min($midnight, $until);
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
        $projectId = $this->database->fetchOne("SELECT valeur FROM parametre WHERE cle = 'ade_project_id'");

        return $projectId ? preg_replace('/([?&]projectId=)[^&]*/i', '${1}' . $projectId, $url) : $url;
    }

    private static function isHaguenauLocation(string $location): bool
    {
        if (preg_match('/\bhaguenau\b|\biut\s+hag\b/iu', $location)) {
            return true;
        }

        // ADE peut exporter uniquement le code de salle, sans le nom du campus.
        $rooms = [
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
        $normalize = static fn(string $room): string => mb_strtolower(preg_replace('/\s+/u', '', trim($room)));
        $known = array_map($normalize, $rooms);
        foreach (preg_split('/[,;]/u', $location) as $room) {
            if (in_array($normalize($room), $known, true)) {
                return true;
            }
        }

        return false;
    }

    private function saveStatus(int $userId, string $url, string $status): void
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
        $timestamp = $status === 'reussi' ? gmdate('Y-m-d H:i:s') : null;
        $this->database->executeStatement(
            'INSERT INTO calendrier_ade (utilisateur_id, url_ical_chiffree, statut_sync, derniere_reussite_le)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE url_ical_chiffree = VALUES(url_ical_chiffree), statut_sync = VALUES(statut_sync),
             derniere_reussite_le = COALESCE(VALUES(derniere_reussite_le), derniere_reussite_le)',
            [$userId, base64_encode($nonce . $tag . $cipher), $status, $timestamp],
        );
    }
}
