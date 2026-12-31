<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app' || gethostbyname('smtp.mail.ovh.net') !== '127.0.0.1') {
    exit(1);
}
require __DIR__ . '/darts-private/api/Database.php';

const API_PORT = 8082;
require __DIR__ . '/api_http.php';

function bootstrap(?string $address, string $status): void
{
    $path = '/app/darts-private/admin-email.txt';
    if ($address !== null) {
        file_put_contents($path, $address . "\r\n");
    }
    exec('php -d openssl.cafile=/tmp/cert.pem darts-private/invite_first_admin.php 2>&1', $lines, $code);
    check(implode("\n", $lines) === $status, "commande privée $status");
    check($code === (in_array($status, ['sent', ''], true) ? 0 : 1), 'code de sortie');
    check(!is_file($path), 'aucune commande en attente');
}

function lastToken(string $recipient): string
{
    $messages = file('/tmp/deliveries');
    [$to, $body] = json_decode(end($messages), true, flags: JSON_THROW_ON_ERROR);
    check($to === $recipient, 'destinataire');
    check((bool) preg_match("~Content-Type: text/plain;[^\r\n]*\r\nContent-Transfer-Encoding: base64\r\n\r\n([a-z0-9+/=\r\n]+)~i", $body, $parts), 'message');
    check((bool) preg_match('~https://darts-master.fr/#inscription/([a-f0-9]{64})~', base64_decode($parts[1], true), $link), 'lien');
    return $link[1];
}

$configPath = '/app/darts-private/database.json';
$config = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
check($config['host'] === '127.0.0.1' && $config['database'] === 'darts_session_test', 'configuration de test');
$config['database'] = 'darts_registration_test';
file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
$db = connectDatabase($configPath);
check($db->query('SELECT DATABASE()')->fetchColumn() === 'darts_registration_test', 'base isolée');
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 0, 'base vide');
$initial = count(file('/tmp/deliveries'));
$email = 'owner@example.org';
bootstrap(null, '');
touch('/tmp/reject-next');
bootstrap($email, 'unsent');
bootstrap('other@example.org', 'bootstrap_locked');
bootstrap($email, 'sent');
bootstrap($email, 'bootstrap_locked');
bootstrap(null, '');
check(count(file('/tmp/deliveries')) === $initial + 1, 'un seul envoi initial');
$token = lastToken($email);
$owner = $db->query('SELECT * FROM invitations')->fetchAll();
check(count($owner) === 1 && $owner[0]['token_hash'] === hash('sha256', $token, true), 'invitation initiale unique');
echo "OK commande privée, refus SMTP, adresse verrouillée et reprise unique\n";

$inspect = ['action'=>'inspect', 'token'=>$token];
callApi(null, 405, 'method_not_allowed');
callApi($inspect, 403, 'invalid_origin', origin:'https://other.example.org');
callApi($inspect, 415, 'json_required', type:'text/plain');
callApi($inspect, 422, 'invalid_fields', route:'registration.php?other=1');
callApi('{', 400, 'invalid_json');
callApi(str_repeat('x', 3145729), 413, 'body_too_large');
callApi($inspect, 503, 'service_unavailable', port:8081);
callApi(['action'=>'inspect'], 410, 'invalid_invitation');
callApi(['action'=>'inspect','token'=>str_repeat('0',64)], 410, 'invalid_invitation');
$expected = ['email'=>$email, 'expires_at'=>str_replace(' ', 'T', $owner[0]['expires_at']) . 'Z'];
check(callApi($inspect, 200) === $expected && callApi($inspect, 200) === $expected, 'ouverture répétable');
$pwd = str_repeat('é', 15);
$signup = ['action'=>'register','token'=>$token,'nickname'=>"  Le\u{0301}o  ",'password'=>$pwd,'password_confirmation'=>$pwd];
foreach (['email'=>'other@example.org', 'role'=>'admin', 'kind'=>'player', 'visibility'=>'community'] as $key=>$value) {
    callApi($signup + [$key=>$value], 422, 'invalid_fields');
}
foreach ([' a ', 'ab', str_repeat('x',21), "abc\0d", "a\nb", [], null] as $nickname) {
    callApi(['nickname'=>$nickname] + $signup, 422, 'invalid_nickname');
}
foreach ([str_repeat('é',14), str_repeat('a',129), null] as $password) {
    callApi(['password'=>$password] + $signup, 422, 'invalid_password');
}
callApi(['password_confirmation'=>'incorrect'] + $signup, 422, 'password_mismatch');
callApi($signup + ['country_code'=>'ZZ'], 422, 'invalid_country');
callApi($signup + ['avatar'=>'data:image/png;base64,SGVsbG8='], 422, 'invalid_avatar');
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 0, 'pas de compte prématuré');
echo "OK origine, format, lien réutilisable avant inscription, pseudo, mot de passe, pays et photo\n";

$db->exec("INSERT INTO accounts(email,password_hash,role,status,email_verified_at)
    VALUES ('existing@example.org','test','admin','suspended',UTC_TIMESTAMP(6))");
callApi($signup, 410, 'invalid_invitation');
$db->exec("DELETE FROM accounts WHERE email='existing@example.org'");
[$admin, $cookie] = callApi($signup, 201);
check($admin === ['authenticated'=>true, 'user'=>['nickname'=>'Léo','role'=>'admin']], 'administrateur et pseudo NFC');
check(callApi(null, 200, cookie:$cookie, route:'session.php') === $admin, 'session admin reconnue');
$row = $db->query("SELECT a.*,p.*,s.token_hash FROM accounts a JOIN account_profiles p ON p.account_id=a.id
    JOIN invitations i ON i.accepted_by=a.id JOIN account_sessions s ON s.account_id=a.id
    WHERE i.used_at IS NOT NULL AND i.email=a.email AND a.email_verified_at IS NOT NULL")->fetch();
check($row['email'] === $email && $row['role'] === 'admin' && $row['visibility'] === 'private', 'identité et confidentialité');
check($row['country_code'] === null && $row['avatar_key'] === null, 'profil minimal');
check(password_verify($pwd, $row['password_hash']) && password_get_info($row['password_hash'])['algoName'] === 'argon2id', 'mot de passe');
check($row['token_hash'] === hash('sha256', $cookie, true) && $cookie !== $token, 'session indépendante');
callApi($signup, 410, 'invalid_invitation');
callApi($inspect, 410, 'invalid_invitation');
bootstrap($email, 'admin_exists');
check(count(file('/tmp/deliveries')) === $initial + 1, 'aucune confirmation ou seconde invitation');
echo "OK premier administrateur uniquement, compte vérifié, Argon2id, cookie et lien consommé\n";

$player = 'player@example.org';
callApi(['action'=>'invite','email'=>$player], 200, cookie:$cookie, route:'admin-invitations.php');
$playerToken = lastToken($player);
$second = ['token'=>$playerToken, 'nickname'=>'LÉO', 'country_code'=>'FR'] + $signup;
$available = ['action'=>'nickname', 'token'=>$playerToken];
check(callApi($available + ['nickname'=>' léo '], 200) === ['available'=>false], 'casse');
check(callApi($available + ['nickname'=>'Leo'], 200) === ['available'=>true], 'accent distinct');
callApi($second + ['role'=>'admin'], 422, 'invalid_fields');
callApi($second, 409, 'already_authenticated', cookie:$cookie);
ob_start();
imagepng(imagecreatetruecolor(800, 640));
$second['avatar'] = 'data:image/png;base64,' . base64_encode(ob_get_clean());
callApi($second, 409, 'nickname_taken');
check(glob('/app/darts-private/avatars/*') === [], 'aucune photo orpheline');
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 1, 'annulation du compte en conflit');
$second['nickname'] = 'Leo';
[$account, $playerCookie] = callApi($second, 201);
check($account['user'] === ['nickname'=>'Leo','role'=>'player'], 'joueur');
callApi(null, 403, 'admin_required', cookie:$playerCookie, route:'admin-invitations.php');
$profile = $db->query("SELECT * FROM account_profiles WHERE nickname='Leo'")->fetch();
check($profile['country_code'] === 'FR' && $profile['visibility'] === 'private', 'profil joueur');
$size = getimagesize('/app/darts-private/avatars/' . $profile['avatar_key']);
check($size['mime'] === 'image/jpeg' && $size[0] === 512 && $size[1] === 512, 'photo privée réencodée');
echo "OK invitation joueur, conflit de pseudo sans perte du lien ni photo orpheline, profil facultatif et droits\n";

foreach (['expired','revoked','unsent'] as $state) {
    $invalid = bin2hex(random_bytes(32));
    $sent = match ($state) {
        'unsent' => null,
        'revoked' => gmdate('Y-m-d H:i:s', time() - 3600),
        'expired' => gmdate('Y-m-d H:i:s', time() - 8 * 86400),
    };
    $stmt = $db->prepare('INSERT INTO invitations (email,invited_by,created_at,sent_at,revoked_at,token_hash)
        VALUES (?,?,UTC_TIMESTAMP()-INTERVAL 9 DAY,?,?,?)');
    $stmt->execute(["$state@example.org", $row['id'], $sent, $state === 'revoked' ? gmdate('Y-m-d H:i:s') : null, hash('sha256', $invalid, true)]);
    callApi(['token'=>$invalid] + $signup, 410, 'invalid_invitation');
}
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 2, 'deux comptes au total');
echo "OK invitations expirées, révoquées et non envoyées\n";

// Forcer les deux serveurs PHP à attendre le même verrou MySQL avant de les libérer.
$third = 'race@example.org';
$db->exec("INSERT INTO invitation_requests(email,first_name) VALUES ('race@example.org','Tom')");
$requestId = (int) $db->lastInsertId();
$approved = callApi(['action'=>'approve','id'=>$requestId], 200, cookie:$cookie, route:'admin-invitations.php');
$id = $approved['invitation_id'];
$race = ['token'=>lastToken($third), 'nickname'=>'Tom'] + $signup;
$db->exec("UPDATE accounts SET status='suspended' WHERE role='admin'");
callApi($race, 410, 'invalid_invitation');
$db->exec("UPDATE accounts SET status='active' WHERE role='admin'");
$db->exec("UPDATE invitation_requests SET status='rejected' WHERE id=$requestId");
callApi($race, 410, 'invalid_invitation');
$db->exec("UPDATE invitation_requests SET status='accepted' WHERE id=$requestId");
$statuses = concurrentPosts($db, "SELECT id FROM invitations WHERE id=$id FOR UPDATE", 'registration.php', $race);
check($statuses === [201,410], 'une seule inscription autorisée par le lien');
check($db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 3, 'un seul compte ajouté');
check($db->query('SELECT COUNT(*) FROM account_sessions')->fetchColumn() === 3, 'une seule session ajoutée');
echo "OK demande approuvée, droits de l’expéditeur et double validation simultanée\n";

for ($i=0; $i<90; $i++) {
    $state = json_decode(file_get_contents('/app/darts-private/registration.rate'), true);
    if (max($state['hits']) >= 90) {
        break;
    }
    callApi($inspect, 410, 'invalid_invitation');
}
callApi($inspect, 429, 'rate_limited');
echo "OK limitation des tentatives\n";

[$reconnected, $otherCookie] = callApi(['action'=>'login','email'=>$email,'password'=>$pwd],
    200, route:'auth.php');
check($reconnected === $admin && $otherCookie !== $cookie, 'reconnexion après inscription');
callApi(['action'=>'logout'], 200, cookie:$otherCookie, route:'auth.php');
callApi(null, 401, 'authentication_required', cookie:$otherCookie, route:'admin-invitations.php');
callApi(null, 200, cookie:$cookie, route:'admin-invitations.php');
echo "OK reconnexion de l’administrateur inscrit, déconnexion isolée et droits retirés\n";
