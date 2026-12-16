<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use App\Service\Persistence\OrmStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Convertit les cours ADE en jours locaux tout en protégeant le lien ADE privé. */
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
            throw new \DomainException(
                'Saisissez l’ID utilisateur ADE indiqué après « resources= » dans votre export.',
            );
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
            // Pendant la requête ADE, le membre a pu supprimer ou remplacer son lien.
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
            // Un import vide réussi efface les anciens cours. Un échec conserve le dernier calendrier valide.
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

    /**
     * @return list<array{uid_ical: string, identifiant_occurrence: string, date_locale: string, debut_utc: string, fin_utc: string}>
     */
    public static function parse(string $contents, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return CalendarParser::parse($contents, $start, $end);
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
