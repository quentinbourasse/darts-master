<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
const API_PORT = 8080;
require __DIR__ . '/api_http.php';
require __DIR__ . '/darts-private/api/Database.php';

function demo(array|string|null $data, int $status, ?string $guest = null, ?string $session = null,
              string $origin = 'https://darts-master.fr', string $type = 'application/json',
              string $query = '', int $port = API_PORT, ?string $method = null, bool $issue = false): array
{
    $headers = ["Origin: $origin", "Content-Type: $type"];
    $cookies = [];
    if ($guest !== null) {
        $cookies[] = "__Host-darts_guest=$guest";
    }
    if ($session !== null) {
        $cookies[] = "__Host-darts_session=$session";
    }
    if ($cookies) {
        $headers[] = 'Cookie: ' . implode('; ', $cookies);
    }
    $context = stream_context_create(['http'=>[
        'method'=>$method ?? ($data === null ? 'GET' : 'POST'), 'header'=>$headers,
        'content'=>is_array($data) ? json_encode($data, JSON_THROW_ON_ERROR) : ($data ?? ''),
        'ignore_errors'=>true, 'follow_location'=>0, 'timeout'=>10,
    ]]);
    $body = file_get_contents("http://127.0.0.1:$port/api/guest-trial.php$query", false, $context);
    check(str_contains($http_response_header[0], " $status "), "démo HTTP $status reçu " . $http_response_header[0]);
    $headers = array_map('strtolower', $http_response_header);
    check(in_array('cache-control: no-store', $headers, true), 'aucun cache');
    check(in_array('content-type: application/json; charset=utf-8', $headers, true), 'format JSON');
    check(!preg_match('/token_hash|[0-9a-f]{64}|@example|127\.0\.0\.1/', $body), 'aucun secret ou identifiant personnel');
    $result = json_decode($body, true, flags:JSON_THROW_ON_ERROR);
    $set = preg_grep('/^set-cookie:/i', $http_response_header);
    if ($issue) {
        check(count($set) === 1, 'un cookie invité');
        $cookie = reset($set);
        check((bool) preg_match('/^Set-Cookie: __Host-darts_guest=([0-9a-f]{64});/', $cookie, $matches), 'cookie distinct');
        $lower = strtolower($cookie);
        foreach (['path=/', 'secure', 'httponly', 'samesite=lax'] as $attr) {
            check(in_array($attr, explode('; ', $lower), true), "cookie $attr");
        }
        check(!str_contains($lower, 'domain=') && preg_match('/max-age=(\d+)/', $lower, $age)
            && abs((int) $age[1] - 31536000) <= 1, 'durée et hôte');
        return [$result, $matches[1]];
    }
    check(!$set, 'aucun remplacement du cookie');
    if ($status === 429) {
        check((bool) preg_grep('/^retry-after: [1-9][0-9]*$/', $headers), 'attente indiquée');
    }
    return $result;
}

$db = connectDatabase('/app/darts-private/database.json');
check(in_array($db->query('SELECT DATABASE()')->fetchColumn(),
    ['darts_session_test','darts_registration_test'], true), 'base isolée');
$prepare = ['action'=>'prepare'];
$game = bin2hex(random_bytes(16));
$start = ['action'=>'start','mode'=>'501','game_id'=>$game];
$resume = ['action'=>'resume'] + $start;
$finish = ['action'=>'finish'] + $start;
$abandon = ['action'=>'abandon'] + $start;
$available = ['status'=>'available','mode'=>'501','entries'=>['keypad','board'],'voice'=>true,'bot'=>true,
    'camera'=>false,'full_statistics'=>false,'online'=>false];
$active = ['status'=>'active','game_id'=>$game] + $available;
$finished = ['status'=>'finished','next_actions'=>['login','request_invitation']];

check(demo(null, 200) === ['status'=>'uninitialized'], 'lecture sans cookie');
demo(null, 405, method:'PUT');
demo($prepare, 403, origin:'https://other.example.org');
demo($prepare, 415, type:'text/plain');
demo(null, 422, query:'?game_id=123');
demo('{', 400);
demo('null', 422);
demo(str_repeat('x', 1025), 413);
demo($prepare, 503, port:8081);
check(demo($start, 409) === ['error'=>'guest_cookie_required'], 'cookies refusés');
demo($start, 409, 'bad');
[$state,$browser] = demo($prepare, 200, issue:true);
check($state === $available && demo($prepare, 200, $browser) === $available, 'préparation répétable');
check(demo(null, 200, $browser) === $available, 'état avant démarrage');
foreach (['301','701','cricket',501,null] as $mode) {
    check(demo(['mode'=>$mode] + $start, 422, $browser) === ['error'=>'invalid_mode'], '501 uniquement');
}
foreach ([$prepare + ['browser'=>'x'], $start + ['camera'=>true], $start + ['role'=>'admin'],
          ['game_id'=>str_repeat('A',32)] + $start, ['game_id'=>[]] + $start,
          ['game_id'=>'abc'] + $start, ['action'=>'other'] + $start, ['action'=>'start']] as $invalid) {
    demo($invalid, 422, $browser);
}
demo($resume, 409, $browser);
demo($abandon, 409, $browser);

$account = bin2hex(random_bytes(32));
$stmt = $db->prepare("INSERT INTO account_sessions(account_id,token_hash,expires_at)
    SELECT id,?,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR FROM accounts WHERE status='active' LIMIT 1");
$stmt->execute([hash('sha256', $account, true)]);
check(demo(null, 200, $browser, $account) === ['status'=>'authenticated'], 'priorité à la session');
demo($prepare, 409, null, $account);
check(demo($start, 409, $browser, $account) === ['error'=>'already_authenticated'], 'pas de démo connecté');
check($db->query('SELECT COUNT(*) FROM guest_trials')->fetchColumn() === 0, 'aucun essai consommé');
echo "OK consultation et préparation sans consommation, cookies, session et limites du 501\n";

check(demo($start, 201, $browser) === $active, 'départ');
$row = $db->query('SELECT * FROM guest_trials')->fetch();
check($row['browser_token_hash'] === hash('sha256', $browser, true) && $row['game_id'] === $game, 'empreinte et partie');
check(demo($start, 200, $browser) === $active, 'nouvel envoi du même départ');
check(demo(null, 200, $browser) === $active, 'rechargement');
check(demo($resume, 200, $browser, port:8083) === $active, 'reprise depuis un autre processus');
$new = ['game_id'=>bin2hex(random_bytes(16))] + $start;
check(demo($new, 409, $browser) === ['error'=>'trial_in_progress'], 'seconde partie refusée');
demo(['action'=>'resume'] + $new, 409, $browser);
demo(['action'=>'abandon'] + $new, 409, $browser);
demo($finish, 409, $browser, $account);
[, $other] = demo($prepare, 200, issue:true);
check($other !== $browser, 'deux navigateurs');
demo($resume, 409, $other);
demo($finish, 409, $other);
check(demo($start, 409, $other) === ['error'=>'game_unavailable'], 'identifiant de partie déjà utilisé');
check(demo(null, 200, $other) === $available, 'aucune consommation sur conflit');
check($db->query('SELECT * FROM guest_trials')->fetchAll() === [$row], 'partie préservée');
echo "OK démarrage unique, reprise après interruption, isolation et conflit sans perte de la démo\n";

check(demo($finish, 200, $browser) === $finished, 'fin et choix de connexion');
$end = $db->query('SELECT finished_at FROM guest_trials')->fetchColumn();
check($end !== null && demo($finish, 200, $browser) === $finished, 'fin répétable');
check($db->query('SELECT finished_at FROM guest_trials')->fetchColumn() === $end, 'horodatage conservé');
check(demo(null, 200, $browser) === $finished && demo($prepare, 200, $browser) === $finished, 'essai terminé');
foreach ([$new,$start,$resume] as $attempt) {
    check(demo($attempt, 410, $browser) === ['error'=>'trial_finished'] + $finished, 'aucune nouvelle autorisation');
}
demo($new, 201, $other);
check(demo(['action'=>'abandon'] + $new, 200, $other) === $finished, 'abandon explicite');
demo($new, 410, $other);
echo "OK fin, abandon, refus de rejouer et choix de connexion ou demande d’invitation\n";

// Bloquer la plage d'insertion avant les deux POST, sans masquer les lectures ordinaires.
[, $race] = demo($prepare, 200, issue:true);
$ids = [bin2hex(random_bytes(16)), bin2hex(random_bytes(16))];
$lock = $db->prepare('SELECT game_id FROM guest_trials WHERE browser_token_hash=? FOR UPDATE');
$db->beginTransaction();
try {
    $lock->execute([hash('sha256', $race, true)]);
    $lock->fetch();
    $clients = [];
    foreach ([8080,8083] as $i=>$port) {
        $client = fsockopen('127.0.0.1', $port, timeout:5);
        stream_set_timeout($client, 10);
        $payload = json_encode(['game_id'=>$ids[$i]] + $start, JSON_THROW_ON_ERROR);
        fwrite($client, "POST /api/guest-trial.php HTTP/1.1\r\nHost: darts-master.fr\r\nCookie: __Host-darts_guest=$race\r\n"
            . "Origin: https://darts-master.fr\r\nContent-Type: application/json\r\nConnection: close\r\n"
            . 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
        $clients[] = $client;
    }
    for ($i=0; $i<100; $i++) {
        $waiting = $db->query("SELECT COUNT(*) FROM information_schema.processlist WHERE db=DATABASE()
            AND id<>CONNECTION_ID() AND info LIKE 'INSERT INTO guest_trials%'")->fetchColumn();
        if ($waiting === 2) {
            break;
        }
        usleep(50000);
    }
    check($waiting === 2, 'deux insertions en attente');
} finally {
    $db->rollBack();
}
$statuses = [];
foreach ($clients as $client) {
    $statuses[] = (int) explode(' ', fgets($client))[1];
    fclose($client);
}
check(in_array($statuses, [[201,409],[409,201]], true), 'un seul gagnant');
$winner = $ids[array_search(201, $statuses, true)];
check(demo(null, 200, $race)['game_id'] === $winner, 'bonne partie réservée');
check($db->query('SELECT COUNT(*) FROM guest_trials')->fetchColumn() === 3, 'une ligne par navigateur');
echo "OK deux lancements simultanés sur deux serveurs PHP, une seule réservation\n";

// Simuler la fin du quota dans le compteur temporaire du conteneur.
$file = '/app/darts-private/guest-start.rate';
$rate = json_decode(file_get_contents($file), true, flags:JSON_THROW_ON_ERROR);
check(!str_contains(json_encode($rate), '127.0.0.1'), 'aucune IP en clair');
$rate['hits'][array_key_first($rate['hits'])] = 30;
file_put_contents($file, json_encode($rate, JSON_THROW_ON_ERROR));
[, $fourth] = demo($prepare, 200, issue:true);
demo(['game_id'=>bin2hex(random_bytes(16))] + $start, 429, $fourth);
demo(['game_id'=>$winner] + $resume, 200, $race);
demo(['game_id'=>$winner] + $finish, 200, $race);
check($db->query('SELECT COUNT(*) FROM guest_trials WHERE finished_at IS NULL')->fetchColumn() === 0, 'toutes clôturées');
echo "OK limitation des créations sans bloquer la reprise ni la fin\n";
