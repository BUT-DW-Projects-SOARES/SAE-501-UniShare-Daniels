<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Convertit les cours de Haguenau en jours locaux tout en protégeant le lien ADE privé. */
final class CalendarImport
{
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
        $snapshot = $this->orm->one('calendrier_ade', ['utilisateur_id' => $userId]);
        try {
            $rows = $this->download($source);
        } catch (\Throwable) {
            $this->orm->transactional(function (Connection $db) use ($userId, $url, $snapshot): void {
                if ($this->matchesSnapshot($userId, $snapshot)) {
                    $this->saveStatus($userId, $url, 'echec');
                }
            });
            throw new \DomainException('Le calendrier ADE est inaccessible ou son export iCal est invalide.');
        }

        // Un import invalide doit conserver les derniers créneaux utilisables.
        $applied = $this->orm->transactional(function (Connection $db) use ($userId, $url, $rows, $snapshot): bool {
            if (!$this->matchesSnapshot($userId, $snapshot)) {
                return false;
            }
            $this->saveStatus($userId, $url, 'reussi');
            $calendar = $this->orm->one('calendrier_ade', ['utilisateur_id' => $userId])['id'];
            $this->orm->delete('creneau_cours', ['calendrier_id' => $calendar]);
            $this->orm->insertMany(
                'creneau_cours',
                array_map(static fn(array $row): array => $row + ['calendrier_id' => $calendar], $rows),
            );
            return true;
        });

        if (!$applied) {
            throw new \DomainException('Le lien ADE a été modifié ou supprimé pendant la synchronisation.');
        }
        return count($rows);
    }

    private function matchesSnapshot(int $userId, ?array $snapshot): bool
    {
        $db = $this->orm->connection();
        if (
            !$db->fetchOne(
                'SELECT id FROM utilisateur WHERE id = ? AND suspendu_le IS NULL AND anonymise_le IS NULL FOR UPDATE',
                [$userId],
            )
        ) {
            return false;
        }
        $current = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id = ? FOR UPDATE', [$userId]);
        return $snapshot === null
            ? $current === false
            : $current &&
                    (int) $current['id'] === (int) $snapshot['id'] &&
                    $current['url_ical_chiffree'] === $snapshot['url_ical_chiffree'];
    }

    /** Ignore les réponses devenues obsolètes pendant le téléchargement. */
    public function syncExisting(array $snapshot): string
    {
        $claimed = $this->orm->transactional(function () use ($snapshot): bool {
            if (
                !$this->matchesSnapshot((int) $snapshot['utilisateur_id'], $snapshot) ||
                !$this->activeUser((int) $snapshot['utilisateur_id'])
            ) {
                return false;
            }
            // La tentative reste datée même si l'écriture des cours échoue ensuite.
            $this->orm->update(
                'calendrier_ade',
                ['derniere_tentative_le' => gmdate('Y-m-d H:i:s')],
                ['id' => $snapshot['id']],
            );
            return true;
        });
        if (!$claimed) {
            return 'ignore';
        }
        $rows = [];
        $status = 'reussi';
        try {
            $url = $this->decrypt($snapshot['url_ical_chiffree']);
            $rows = $this->download($this->sourceUrl($url));
        } catch (\Throwable) {
            $status = 'echec';
        }

        return $this->orm->transactional(function (Connection $db) use ($snapshot, $rows, $status): string {
            $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$snapshot['utilisateur_id']]);
            $current = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE id = ? FOR UPDATE', [$snapshot['id']]);
            if (
                !$current ||
                $current['url_ical_chiffree'] !== $snapshot['url_ical_chiffree'] ||
                !$this->activeUser((int) $snapshot['utilisateur_id'])
            ) {
                return 'ignore';
            }
            $values = ['derniere_tentative_le' => gmdate('Y-m-d H:i:s'), 'statut_sync' => $status];
            if ($status === 'reussi') {
                $values['derniere_reussite_le'] = $values['derniere_tentative_le'];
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
            return self::parse($contents, $now->modify('-1 month'), $now->modify('+6 months'));
        } finally {
            $response->cancel();
        }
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
        $projectId = $this->orm->one('parametre', ['cle' => 'ade_project_id'])['valeur'] ?? null;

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
        $values = [
            'url_ical_chiffree' => base64_encode($nonce . $tag . $cipher),
            'statut_sync' => $status,
            'derniere_tentative_le' => gmdate('Y-m-d H:i:s'),
        ];
        if ($timestamp !== null) {
            $values['derniere_reussite_le'] = $timestamp;
        }
        $this->orm->save('calendrier_ade', ['utilisateur_id' => $userId], $values);
    }
}
