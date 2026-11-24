<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Résout le projet Unistra annuel avec un accès ADE en lecture seule. */
final class AdeProjectApi
{
    private const ENDPOINT = 'https://adeconsgest.unistra.fr/jsp/webapi';

    public function __construct(
        #[Autowire(env: 'ADE_API_USER')] private readonly string $user,
        #[Autowire(env: 'ADE_API_PASSWORD')] #[\SensitiveParameter] private readonly string $password,
        private readonly ?HttpClientInterface $client = null,
    ) {}

    public function isConfigured(): bool
    {
        return $this->user !== '' && $this->password !== '';
    }

    public static function academicYear(DateTimeImmutable $date): string
    {
        $local = $date->setTimezone(new DateTimeZone('Europe/Paris'));
        $year = (int) $local->format('Y') - ((int) $local->format('n') < 9 ? 1 : 0);
        return $year . '-' . ($year + 1);
    }

    public function projectId(DateTimeImmutable $date): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $client = $this->client ?? HttpClient::create();
        $sessionId = null;
        try {
            $session = $this->request(
                $client,
                ['function' => 'connect'],
                ['auth_basic' => [$this->user, $this->password]],
            );
            $sessionId = $session->tagName === 'session' ? $session->getAttribute('id') : '';
            if (!preg_match('/^[A-Za-z0-9._~-]{1,256}$/D', $sessionId)) {
                $sessionId = null;
                return null;
            }

            $projects = $this->request($client, [
                'function' => 'getProjects',
                'detail' => 4,
                'sessionId' => $sessionId,
            ]);
            if ($projects->tagName !== 'projects') {
                return null;
            }

            $name = 'Unistra ' . self::academicYear($date);
            $matches = [];
            foreach ($projects->getElementsByTagName('project') as $project) {
                if (strcasecmp(trim($project->getAttribute('name')), $name) === 0) {
                    $matches[] = $project;
                }
            }

            $project = count($matches) === 1 ? $matches[0] : null;
            $id = $project?->getAttribute('id') ?? '';
            return $project?->getAttribute('loaded') === 'true' && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1
                ? $id
                : null;
        } catch (ExceptionInterface | \UnexpectedValueException) {
            return null;
        } finally {
            if ($sessionId !== null) {
                try {
                    $this->request($client, ['function' => 'disconnect', 'detail' => 4, 'sessionId' => $sessionId]);
                } catch (ExceptionInterface | \UnexpectedValueException) {
                    // Une session expirée ne remet pas en cause le projet déjà lu.
                }
            }
        }
    }

    private function request(HttpClientInterface $client, array $query, array $options = []): DOMElement
    {
        $response = $client->request(
            'GET',
            self::ENDPOINT,
            $options + [
                'query' => $query,
                'max_redirects' => 0,
                'timeout' => 4,
                'max_duration' => 4,
                'buffer' => false,
            ],
        );
        try {
            if ($response->getStatusCode() !== 200) {
                throw new \UnexpectedValueException();
            }
            $xml = '';
            foreach ($client->stream($response) as $chunk) {
                $xml .= $chunk->getContent();
                if (strlen($xml) > 65536) {
                    throw new \UnexpectedValueException();
                }
            }
        } finally {
            $response->cancel();
        }

        $document = new DOMDocument();
        if (
            $xml === '' ||
            !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ||
            $document->doctype !== null ||
            $document->documentElement === null
        ) {
            throw new \UnexpectedValueException();
        }

        return $document->documentElement;
    }
}
