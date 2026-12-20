<?php

if (PHP_SAPI !== 'cli' || !defined('UNISHARE_QA_VERIFIED')) {
    http_response_code(404);
    exit(2);
}

function http(string $session, string $path, ?array $fields = null): array
{
    global $base, $dir;
    $url = qaRequestUrl($base, str_starts_with($path, '/') ? $base . $path : $path);
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEFILE => $dir . '/' . $session . '.cookies',
        CURLOPT_COOKIEJAR => $dir . '/' . $session . '.cookies',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    if ($fields !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            array_filter($fields, static fn($value) => $value instanceof CURLFile)
                ? $fields
                : http_build_query($fields),
        );
    }
    for ($redirects = 0; $redirects <= 5; ++$redirects) {
        $body = curl_exec($curl);
        if ($body === false) {
            throw new RuntimeException('Requête HTTPS échouée');
        }
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        if (!in_array($status, [301, 302, 303, 307, 308], true) || !$location) {
            return ['body' => $body, 'status' => $status, 'url' => $url];
        }
        $url = qaRequestUrl($base, $location);
        curl_setopt($curl, CURLOPT_URL, $url);
        if (in_array($status, [301, 302, 303], true)) {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        }
    }
    throw new RuntimeException('Trop de redirections HTTPS.');
}
function token(array $page, string $actionPart): string
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $page['body']);
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//form') as $form) {
        if (str_contains($form->getAttribute('action'), $actionPart)) {
            foreach ($xp->query('.//input[@name="_csrf_token"]', $form) as $input) {
                return $input->getAttribute('value');
            }
        }
    }
    throw new RuntimeException('Formulaire introuvable: ' . $actionPart);
}
function submit(string $session, string $pagePath, string $action, array $fields = []): array
{
    $page = http($session, $pagePath);
    $fields['_csrf_token'] = token($page, $action);
    return http($session, $action, $fields);
}
function mailPath(string $contains): string
{
    global $base, $ledger;
    foreach (array_reverse($ledger['mails']) as $mail) {
        if (preg_match('~https://[^\s]+' . preg_quote($contains, '~') . '[^\s]*~u', $mail['text'], $match)) {
            return qaMailPath($base, $match[0]);
        }
    }
    throw new RuntimeException('Lien mail absent');
}
function login(string $session, string $email, string $password): array
{
    return submit($session, '/connexion', '/connexion', [
        'email' => $email,
        'password' => $password,
        '_remember_me' => '1',
    ]);
}
function makeAccount(string $email, string $role = 'ROLE_ENSEIGNANT'): int
{
    global $db, $ledger;
    $db->insert('utilisateur', [
        'email' => $email,
        'prenom' => 'Vérification',
        'nom' => 'UniShare',
        'mot_de_passe_hash' => password_hash($ledger['password'], PASSWORD_DEFAULT),
        'role' => $role,
        'email_verifie_le' => gmdate('Y-m-d H:i:s'),
        'approuve_le' => gmdate('Y-m-d H:i:s'),
        'notifications_email' => 0,
    ]);
    return (int) $db->lastInsertId();
}
