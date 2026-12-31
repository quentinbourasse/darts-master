<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
const API_PORT = 8080;
require __DIR__ . '/api_http.php';
require __DIR__ . '/darts-private/api/Database.php';

$db = connectDatabase('/app/darts-private/database.json');
check(in_array($db->query('SELECT DATABASE()')->fetchColumn(),
    ['darts_session_test','darts_registration_test'], true), 'base isolée');
$password = '  ' . bin2hex(random_bytes(12)) . 'é  ';
$insert = $db->prepare('INSERT INTO accounts (email,password_hash,email_verified_at)
    VALUES (?,?,UTC_TIMESTAMP(6))');
$insert->execute(['auth@example.org', password_hash($password, PASSWORD_ARGON2ID,
    ['memory_cost'=>19456, 'time_cost'=>2, 'threads'=>1])]);
$id = (int) $db->lastInsertId();
$db->exec("INSERT INTO account_profiles (account_id,nickname) VALUES ($id,'Luna')");
$login = ['action'=>'login','email'=>' AUTH@example.org ', 'password'=>$password];
$logout = ['action'=>'logout'];
$guest = ['authenticated'=>false,'user'=>null];
$user = ['authenticated'=>true, 'user'=>['nickname'=>'Luna','role'=>'player']];

callApi(null, 405, 'method_not_allowed', route:'auth.php');
callApi($login, 403, 'invalid_origin', route:'auth.php', origin:'https://other.example.org');
callApi($login, 415, 'json_required', route:'auth.php', type:'text/plain');
callApi($login, 422, 'invalid_fields', route:'auth.php?other=1');
callApi('{', 400, 'invalid_json', route:'auth.php');
callApi(str_repeat('x', 4097), 413, 'body_too_large', route:'auth.php');
foreach ([$login + ['role'=>'admin'], $logout + ['token'=>'x'], ['action'=>'login'],
          ['email'=>'bad'] + $login, ['password'=>null] + $login, ['password'=>''] + $login] as $body) {
    callApi($body, 422, 'invalid_fields', route:'auth.php');
}
callApi($login, 503, 'service_unavailable', route:'auth.php', port:8081);
echo "OK format de connexion, origine, champs et indisponibilité de la base\n";

callApi(['password'=>trim($password)] + $login, 401, 'invalid_credentials', route:'auth.php');
callApi(['email'=>'absent@example.org'] + $login, 401, 'invalid_credentials', route:'auth.php');
$db->exec("UPDATE accounts SET status='suspended' WHERE id=$id");
callApi($login, 401, 'invalid_credentials', route:'auth.php');
check($db->query("SELECT last_login_at FROM accounts WHERE id=$id")->fetchColumn() === null, 'aucune connexion');
check($db->query("SELECT COUNT(*) FROM account_sessions WHERE account_id=$id")->fetchColumn() === 0, 'aucune session');
$db->exec("UPDATE accounts SET status='active' WHERE id=$id");
echo "OK même refus pour adresse inconnue, mot de passe erroné et compte suspendu\n";

$old = bin2hex(random_bytes(32));
[$one, $first] = callApi($login, 200, cookie:$old, route:'auth.php');
[$two, $second] = callApi($login, 200, route:'auth.php');
check($one === $user && $two === $user && $first !== $second && $first !== $old, 'sessions indépendantes');
check(callApi(null, 200, cookie:$old, route:'session.php') === $guest, 'ancien cookie ignoré');
check(callApi(null, 200, cookie:$first, route:'session.php') === $user, 'premier appareil');
callApi($login, 409, 'already_authenticated', cookie:$first, route:'auth.php');
check($db->query("SELECT COUNT(*) FROM account_sessions WHERE account_id=$id")->fetchColumn() === 2, 'deux sessions');
check($db->query("SELECT last_login_at FROM accounts WHERE id=$id")->fetchColumn() !== null, 'dernière connexion');
$find = $db->prepare("SELECT revoked_at,TIMESTAMPDIFF(SECOND,created_at,expires_at) AS duration
    FROM account_sessions WHERE account_id=? AND token_hash=?");
$find->execute([$id, hash('sha256', $first, true)]);
check($find->fetch() === ['revoked_at'=>null, 'duration'=>86400], 'empreinte et validité 24 h');
echo "OK adresse sans distinction de casse, session sur deux appareils et durée de 24 h\n";

callApi($logout, 403, 'invalid_origin', cookie:$first, route:'auth.php', origin:'null');
callApi($logout, 503, 'service_unavailable', cookie:$first, route:'auth.php', port:8081);
check(callApi(null, 200, cookie:$first, route:'session.php') === $user, 'session conservée sur échec');
foreach ([$first, $first, 'malformed', null] as $cookie) {
    check(callApi($logout, 200, cookie:$cookie, route:'auth.php') === $guest, 'déconnexion idempotente');
}
$find->execute([$id, hash('sha256', $first, true)]);
check($find->fetch()['revoked_at'] !== null, 'révocation en base');
check(callApi(null, 200, cookie:$first, route:'session.php') === $guest, 'ancien cookie inutilisable');
check(callApi(null, 200, cookie:$second, route:'session.php') === $user, 'second appareil intact');
$db->exec("UPDATE accounts SET status='suspended' WHERE id=$id");
callApi($logout, 200, cookie:$second, route:'auth.php');
$db->exec("UPDATE accounts SET status='active' WHERE id=$id");
check(callApi(null, 200, cookie:$second, route:'session.php') === $guest, 'révocation même pendant suspension');
echo "OK révocation côté serveur, expiration du cookie et déconnexion isolée\n";

// Une modification du mot de passe s'intercale entre password_verify et l'écriture.
$db->beginTransaction();
try {
    $db->exec("UPDATE accounts SET password_hash='changed' WHERE id=$id");
    $client = fsockopen('127.0.0.1', API_PORT, timeout:5);
    stream_set_timeout($client, 10);
    $payload = json_encode($login, JSON_THROW_ON_ERROR);
    fwrite($client, "POST /api/auth.php HTTP/1.1\r\nHost: darts-master.fr\r\n"
        . "Origin: https://darts-master.fr\r\nContent-Type: application/json\r\nConnection: close\r\n"
        . 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
    for ($i=0; $i<100; $i++) {
        $waiting = $db->query("SELECT COUNT(*) FROM information_schema.processlist WHERE db=DATABASE()
            AND id<>CONNECTION_ID() AND info LIKE '%FROM accounts a JOIN account_profiles%FOR UPDATE%'")->fetchColumn();
        if ($waiting === 1) {
            break;
        }
        usleep(50000);
    }
    check($waiting === 1, 'relecture de la connexion sous verrou');
    $db->commit();
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
check(str_contains(fgets($client), ' 401 '), 'identifiants modifiés pendant la connexion');
fclose($client);
check($db->query("SELECT COUNT(*) FROM account_sessions WHERE account_id=$id")->fetchColumn() === 2, 'aucune session de plus');
echo "OK modification simultanée du mot de passe pendant une connexion\n";

for ($i=0; $i<10; $i++) {
    $address = $i % 2 ? 'test-quota@example.org' : 'TEST-QUOTA@example.org';
    callApi(['email'=>$address] + $login, 401, 'invalid_credentials', route:'auth.php');
}
callApi(['email'=>'test-quota@example.org'] + $login, 429, 'rate_limited', route:'auth.php');
$counts = file_get_contents('/app/darts-private/login-email.rate');
check(!str_contains($counts, '@') && !str_contains($counts, $password), 'compteur sans adresse ni mot de passe');
$ip = file_get_contents('/app/darts-private/login-ip.rate');
check(!str_contains($ip, '127.0.0.1'), 'compteur sans IP brute');
$used = max(json_decode($ip, true, flags:JSON_THROW_ON_ERROR)['hits']);
check($used < 30, 'quota réseau encore disponible');
for ($i=$used; $i<30; $i++) {
    callApi(['email'=>"network-$i@example.org"] + $login, 401, 'invalid_credentials', route:'auth.php');
}
callApi(['email'=>'limit@example.org'] + $login, 429, 'rate_limited', route:'auth.php');
callApi($logout, 200, route:'auth.php');
check($db->query('SELECT COUNT(*) FROM guest_trials')->fetchColumn() === 0, 'aucune démo consommée');
echo "OK quotas par adresse e-mail et réseau, déconnexion toujours accessible\n";
