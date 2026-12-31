<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

// Exécution uniquement dans l'environnement jetable de check_api_session.py.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
require __DIR__ . '/darts-private/api/Database.php';
putenv('DARTS_DB_CONFIG=/app/darts-private/database.json');

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException("Échec du test $test.");
    }
}

function checkSession(string $test, ?string $cookie, array $expected, int $status = 200,
                      string $method = 'GET', int $port = 8080, string $query = ''): void
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => $cookie === null ? [] : ['Cookie: __Host-darts_session=' . $cookie],
        'timeout' => 5,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    $url = "http://127.0.0.1:$port/api/session.php$query";
    $body = file_get_contents($url, false, $context);
    $headers = array_map('strtolower', $http_response_header);
    verify(str_contains($headers[0], " $status "), "$test HTTP");
    verify(in_array('cache-control: no-store', $headers, true), "$test cache");
    verify(in_array('content-type: application/json; charset=utf-8', $headers, true), "$test type");
    verify(in_array('x-content-type-options: nosniff', $headers, true), "$test nosniff");
    verify(!preg_grep('/^set-cookie:/', $headers), "$test cookie");
    if ($status === 405) {
        verify(in_array('allow: get', $headers, true), "$test méthodes");
    }
    verify(json_decode($body, true, flags: JSON_THROW_ON_ERROR) === $expected, "$test JSON");
    echo "OK $test\n";
}

$deadline = time() + 90;
do {
    try {
        $db = connectDatabase();
        break;
    } catch (PDOException $e) {
        if (time() >= $deadline) {
            throw $e;
        }
        usleep(250000);
    }
} while (true);
verify($db->query('SELECT DATABASE()')->fetchColumn() === 'darts_session_test', 'base isolée');
verify((int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 0, 'base vide');
foreach ([8080, 8081] as $port) {
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, timeout: 1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100000);
    }
}

$db->exec("INSERT INTO accounts (email,password_hash,role,email_verified_at) VALUES
    ('player@example.org','test','player',UTC_TIMESTAMP(6)),
    ('admin@example.org','test','admin',UTC_TIMESTAMP(6))");
$db->exec("INSERT INTO account_profiles (account_id,nickname) VALUES (1,'Léo'),(2,'Admin')");
$fixture = $db->prepare("INSERT INTO account_sessions
    (account_id,token_hash,created_at,expires_at) VALUES (?,?,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,?)");
$tokens = [];
foreach ([1, 2, 1, 1] as $index => $account) {
    $tokens[$index] = bin2hex(random_bytes(32));
    $fixture->execute([$account, hash('sha256', $tokens[$index], true),
        gmdate('Y-m-d H:i:s', time() + ($index === 2 ? -3600 : 3600))]);
}
[$player, $admin, $expired, $revoked] = $tokens;
$db->exec('UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE id=4');
$guest = ['authenticated' => false, 'user' => null];
checkSession('invité', null, $guest);
checkSession('cookie mal formé', 'invalid', $guest);
checkSession('jeton inconnu', str_repeat('0', 64), $guest);
checkSession('jeton en URL ignoré', null, $guest, query: '?token=' . $player);
checkSession('joueur', $player, ['authenticated'=>true, 'user'=>['nickname'=>'Léo', 'role'=>'player']]);
$expectedAdmin = ['authenticated'=>true, 'user'=>['nickname'=>'Admin', 'role'=>'admin']];
checkSession('administrateur', $admin, $expectedAdmin);
checkSession('session expirée', $expired, $guest);
checkSession('session révoquée', $revoked, $guest);
checkSession('méthode refusée', $player, ['error'=>'method_not_allowed'], 405, 'POST');
checkSession('configuration indisponible', $player, ['error'=>'service_unavailable'], 503, port: 8081);
$db->exec("UPDATE accounts SET status='suspended' WHERE id=1");
checkSession('compte suspendu', $player, $guest);
checkSession('autre compte inchangé', $admin, $expectedAdmin);
verify((int) $db->query('SELECT COUNT(*) FROM account_sessions')->fetchColumn() === 4, 'nombre de sessions');
verify((int) $db->query('SELECT COUNT(*) FROM guest_trials')->fetchColumn() === 0, 'aucune démo consommée');
