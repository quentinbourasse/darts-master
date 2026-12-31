<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
require __DIR__ . '/darts-private/api/Database.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException("Échec du test $test.");
    }
}

function submit(string $test, array|string $data, int $status = 202, ?string $error = null,
                string $method = 'POST', string $type = 'application/json; charset=utf-8', int $port = 8080): void
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => ["Content-Type: $type"],
        'content' => is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR),
        'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $body = file_get_contents("http://127.0.0.1:$port/api/invitation-requests.php", false, $context);
    $headers = array_map('strtolower', $http_response_header);
    check(str_contains($headers[0], " $status "), "$test HTTP " . $headers[0]);
    check(in_array('cache-control: no-store', $headers, true), "$test cache");
    check(in_array('content-type: application/json; charset=utf-8', $headers, true), "$test JSON");
    check(!preg_grep('/^set-cookie:/', $headers), "$test cookie");
    if ($status === 405) {
        check(in_array('allow: post', $headers, true), "$test méthodes");
    }
    if ($status === 429) {
        check((bool) preg_grep('/^retry-after: [1-9][0-9]*$/', $headers), "$test délai");
    }
    $expected = $error === null ? ['status' => 'received'] : ['error' => $error];
    check(json_decode($body, true, flags: JSON_THROW_ON_ERROR) === $expected, "$test réponse");
    echo "OK $test\n";
}

// Les fixtures des sessions sont créées dans la même base temporaire.
$db = connectDatabase('/app/darts-private/database.json');
check($db->query('SELECT DATABASE()')->fetchColumn() === 'darts_session_test', 'base isolée');
check($db->query("SELECT COUNT(*) FROM schema_migrations WHERE version='0003'")->fetchColumn() == 1, 'migration 0003');
$db->exec("INSERT INTO invitations (email,invited_by,token_hash,sent_at)
    VALUES ('invite@example.org',2,REPEAT('x',32),UTC_TIMESTAMP(6))");
$valid = ['email' => 'alice@example.org', 'first_name' => 'Alice'];
submit('méthode', '', 405, 'method_not_allowed', method: 'GET');
submit('format', $valid, 415, 'json_required', type: 'text/plain');
submit('JSON incomplet', '{', 400, 'invalid_json');
submit('corps trop long', str_repeat('x', 8193), 413, 'body_too_large');
submit('prénom absent', ['email' => 'alice@example.org'], 422, 'invalid_fields');
foreach ([
    'prénom vide' => ['first_name' => " \t\u{00a0} "],
    'prénom trop long' => ['first_name' => str_repeat('é', 81)],
    'prénom invalide' => ['first_name' => ['Alice']],
    'adresse invalide' => ['email' => 'alice'],
    'message trop long' => ['message' => str_repeat('é', 501)],
    'message invalide' => ['message' => 1],
    'champ interdit' => ['status' => 'accepted'],
] as $test => $data) {
    submit($test, $data + $valid, 422, 'invalid_fields');
}
check($db->query('SELECT COUNT(*) FROM invitation_requests')->fetchColumn() == 0, 'aucune demande invalide');

submit('sans message', $valid);
submit('doublon avec casse différente', ['email'=>'ALICE@example.org','first_name'=>'Autre','message'=>'test']);
submit('compte existant', ['email'=>'ADMIN@example.org'] + $valid);
submit('invitation ouverte', ['email'=>'invite@example.org'] + $valid);
check($db->query('SELECT email,first_name,message,status FROM invitation_requests')->fetchAll() === [
    $valid + ['message' => null, 'status' => 'pending'],
], 'original conservé sans divulgation');

$text = "J’aimerais essayer.\nMerci 🎯";
submit('prénom et message Unicode', [
    'email'=>'  lea@example.org ', 'first_name'=>'  Léa-Marie  ', 'message'=>" $text ",
]);
$row = $db->query("SELECT first_name,message FROM invitation_requests WHERE email='lea@example.org'")->fetch();
check($row === ['first_name'=>'Léa-Marie','message'=>$text], 'valeurs normalisées');
submit('limites incluses', [
    'email'=>'max@example.org', 'first_name'=>str_repeat('É',80), 'message'=>str_repeat('🎯',500),
]);
submit('message vide', ['email'=>'vide@example.org','message'=>'  '] + $valid);
check($db->query("SELECT message FROM invitation_requests WHERE email='vide@example.org'")->fetchColumn() === null, 'message NULL');
$db->exec("UPDATE invitation_requests SET status='rejected',reviewed_at=UTC_TIMESTAMP(6),reviewed_by=2
    WHERE email='alice@example.org'");
submit('nouvelle demande après refus', $valid);
submit('configuration indisponible', $valid, 503, 'service_unavailable', port: 8081);
submit('message null', ['email'=>'null@example.org','message'=>null] + $valid);
submit('limitation', ['email'=>'limit@example.org'] + $valid, 429, 'rate_limited');
check($db->query('SELECT COUNT(*) FROM invitation_requests')->fetchColumn() == 6, 'volume des demandes');
check($db->query('SELECT COUNT(*) FROM invitations')->fetchColumn() == 1, 'aucune invitation automatique');
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() == 2, 'aucun compte créé');
check($db->query('SELECT COUNT(*) FROM guest_trials')->fetchColumn() == 0, 'aucune démo consommée');
