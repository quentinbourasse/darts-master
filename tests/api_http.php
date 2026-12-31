<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("Échec du test $test.");
    }
}

function callApi(array|string|null $data, int $status, ?string $error = null, ?string $cookie = null,
                 string $route = 'registration.php', string $origin = 'https://darts-master.fr',
                 string $type = 'application/json', int $port = API_PORT, bool $clearCookie = false): array
{
    $headers = ["Origin: $origin", "Content-Type: $type"];
    if ($cookie !== null) {
        $headers[] = "Cookie: __Host-darts_session=$cookie";
    }
    if ($route === 'admin-invitations.php') {
        $headers[] = 'X-Darts-Admin: 1';
    }
    $context = stream_context_create(['http' => [
        'method' => $data === null ? 'GET' : 'POST',
        'content' => is_array($data) ? json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : ($data ?? ''),
        'header' => $headers, 'ignore_errors' => true, 'timeout' => 15, 'follow_location' => 0,
    ]]);
    $body = file_get_contents("http://127.0.0.1:$port/api/$route", false, $context);
    check(str_contains($http_response_header[0], " $status "), "$route attendu $status, reçu " . $http_response_header[0]);
    $headers = array_map('strtolower', $http_response_header);
    check(in_array('cache-control: no-store', $headers, true), 'cache');
    check(!preg_match('/token_hash|password_hash|argon2id|[a-f0-9]{64}/', $body), 'réponse sans secret');
    $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    if ($error !== null) {
        check($result === ['error' => $error], "erreur attendue $error");
    }
    if ($status === 429) {
        check((bool) preg_grep('/^retry-after: [1-9][0-9]*$/', $headers), 'attente indiquée');
    }
    $cookies = preg_grep('/^set-cookie:/', $headers);
    $auth = $route === 'auth.php' && $status === 200;
    if ($status === 201 || ($auth && $data['action'] === 'login')) {
        check(count($cookies) === 1, 'un seul cookie');
        $header = reset($cookies);
        check((bool) preg_match('/^set-cookie: __host-darts_session=([0-9a-f]{64});/', $header, $session), 'session');
        foreach (['path=/', 'secure', 'httponly', 'samesite=lax'] as $attr) {
            check(in_array($attr, explode('; ', $header), true), "cookie $attr");
        }
        check(!str_contains($header, 'domain='), 'cookie limité à l’hôte');
        return [$result, $session[1]];
    }
    if ($clearCookie || ($auth && $data['action'] === 'logout')) {
        check(count($cookies) === 1, 'suppression du cookie');
        $header = reset($cookies);
        check(str_starts_with($header, 'set-cookie: __host-darts_session=deleted;'), 'cookie supprimé');
        foreach (['path=/', 'secure', 'httponly', 'samesite=lax', 'max-age=0'] as $attr) {
            check(in_array($attr, explode('; ', $header), true), "suppression $attr");
        }
        check(!str_contains($header, 'domain='), 'cookie limité à l’hôte');
    } else {
        check(!$cookies, 'pas de cookie');
    }
    return $result;
}

// Forcer deux serveurs PHP à attendre le même verrou MySQL avant de les libérer.
function concurrentPosts(PDO $db, string $lock, string $route, array $race): array
{
    $db->beginTransaction();
    try {
        $db->query($lock)->fetch();
        $clients = [];
        $payload = json_encode($race, JSON_THROW_ON_ERROR);
        foreach ([8080, 8082] as $port) {
            $client = fsockopen('127.0.0.1', $port, timeout: 5);
            stream_set_timeout($client, 10);
            fwrite($client, "POST /api/$route HTTP/1.1\r\nHost: darts-master.fr\r\n"
                . "Origin: https://darts-master.fr\r\nContent-Type: application/json\r\nConnection: close\r\n"
                . 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
            $clients[] = $client;
        }
        for ($i=0; $i<100; $i++) {
            $waiting = $db->query("SELECT COUNT(*) FROM information_schema.processlist WHERE db=DATABASE()
                AND id<>CONNECTION_ID() AND info LIKE '%FOR UPDATE%'")->fetchColumn();
            if ($waiting === 2) {
                break;
            }
            usleep(50000);
        }
        check($waiting === 2, 'deux validations concurrentes au verrou');
    } finally {
        $db->rollBack();
    }
    $statuses = [];
    foreach ($clients as $client) {
        $statuses[] = (int) explode(' ', fgets($client))[1];
        fclose($client);
    }
    sort($statuses);
    return $statuses;
}
