<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;
use function DartsMaster\Api\hashAccountPassword;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app' || gethostbyname('smtp.mail.ovh.net') !== '127.0.0.1') {
    exit(1);
}
const API_PORT = 8082;
const RESET = 'password-reset.php';
require __DIR__ . '/api_http.php';
require __DIR__ . '/darts-private/api/Database.php';
require __DIR__ . '/darts-private/api/Password.php';

function requestLink(string $address, ?string $recipient): ?string
{
    $count = count(file('/tmp/deliveries'));
    $result = callApi(['action'=>'request','email'=>$address], 202, route:RESET);
    check($result === ['status'=>'received'], 'réponse uniforme');
    // Le serveur PHP de test est mono-processus. L'appel suivant attend la fin de l'envoi.
    callApi(null, 200, route:'session.php');
    $messages = file('/tmp/deliveries');
    if ($recipient === null) {
        check(count($messages) === $count, 'aucun message');
        return null;
    }
    check(count($messages) === $count + 1, 'un seul courriel');
    [$to,$body] = json_decode(end($messages), true, flags:JSON_THROW_ON_ERROR);
    check($to === $recipient && str_contains($body, 'noreply@darts-master.fr'), 'adresse enregistrée');
    check(str_contains($body, 'Content-ID: <darts-banner>'), 'bandeau intégré');
    $token = null;
    foreach (['plain','html'] as $type) {
        check((bool) preg_match("~Content-Type: text/$type;[^\r\n]*\r\nContent-Transfer-Encoding: base64\r\n\r\n([a-z0-9+/=\r\n]+)~i", $body, $parts), "partie $type");
        $content = base64_decode($parts[1], true);
        check((bool) preg_match('~https://darts-master\.fr/#mot-de-passe/([a-f0-9]{64})~', $content, $link), "lien $type");
        check(str_contains($content, '30 minutes') && str_contains($content, 'une seule fois'), 'durée et usage');
        if ($type === 'html') {
            check(str_contains($content, 'cid:darts-banner') && str_contains($content, 'href="' . $link[0] . '"')
                && str_contains($content, '#deff42') && $token === $link[1], 'bouton HTML et même lien');
        }
        $token = $link[1];
    }
    return $token;
}

$db = connectDatabase('/app/darts-private/database.json');
check($db->query('SELECT DATABASE()')->fetchColumn() === 'darts_registration_test', 'base isolée');
$old = bin2hex(random_bytes(16));
$new = ' é ' . bin2hex(random_bytes(16));
$email = 'reset@example.org';
$insert = $db->prepare('INSERT INTO accounts(email,password_hash,email_verified_at) VALUES (?,?,UTC_TIMESTAMP(6))');
$insert->execute([$email, hashAccountPassword($old)]);
$id = (int) $db->lastInsertId();
$db->exec("INSERT INTO account_profiles(account_id,nickname) VALUES ($id,'Nora')");
$login = ['action'=>'login','email'=>$email,'password'=>$old];
[$user,$first] = callApi($login, 200, route:'auth.php');
[, $second] = callApi($login, 200, route:'auth.php');
$adminToken = bin2hex(random_bytes(32));
$stmt = $db->prepare("INSERT INTO account_sessions(account_id,token_hash,expires_at)
    SELECT id,?,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR FROM accounts WHERE role='admin'");
$stmt->execute([hash('sha256', $adminToken, true)]);

$request = ['action'=>'request','email'=>$email];
callApi(null, 405, 'method_not_allowed', route:RESET);
callApi($request, 403, 'invalid_origin', route:RESET, origin:'https://other.example.org');
callApi($request, 415, 'json_required', route:RESET, type:'text/plain');
callApi($request, 422, 'invalid_fields', route:RESET . '?other=1');
callApi('{', 400, 'invalid_json', route:RESET);
callApi(str_repeat('x', 4097), 413, 'body_too_large', route:RESET);
callApi(['email'=>'bad'] + $request, 422, 'invalid_fields', route:RESET);
callApi($request + ['role'=>'admin'], 422, 'invalid_fields', route:RESET);
callApi(['action'=>'inspect'], 503, 'service_unavailable', route:RESET, port:8081);
requestLink('unknown@example.org', null);
$db->exec("UPDATE accounts SET status='suspended' WHERE id=$id");
requestLink($email, null);
$db->exec("UPDATE accounts SET status='active' WHERE id=$id");
check($db->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn() === 0, 'aucun lien non autorisé');
echo "OK origine, format, réponse uniforme et aucun envoi pour un compte inconnu ou suspendu\n";

$token = requestLink(' RESET@example.org ', $email);
$inspect = ['action'=>'inspect','token'=>$token];
$read = $db->prepare('SELECT token_hash,used_at,revoked_at,TIMESTAMPDIFF(MICROSECOND,created_at,expires_at) AS duration
    FROM password_reset_tokens WHERE account_id=? AND open_slot=1');
$read->execute([$id]);
$link = $read->fetch();
check($link['token_hash'] === hash('sha256', $token, true) && $link['duration'] === 1800000000, 'empreinte et durée exacte');
check(callApi($inspect, 200, route:RESET) === ['status'=>'valid'], 'inspection');
callApi($inspect, 200, route:RESET);
callApi(['token'=>'bad'] + $inspect, 410, 'invalid_reset', route:RESET);
callApi(['token'=>$first] + $inspect, 410, 'invalid_reset', route:RESET);
touch('/tmp/reject-next');
requestLink($email, null);
check(!is_file('/tmp/reject-next'), 'envoi refusé par le serveur SMTP');
callApi($inspect, 200, route:RESET);
callApi($request, 429, 'rate_limited', route:RESET);
echo "OK courriel HTML et texte, lien de 30 minutes, refus SMTP sans perte du lien et quota par adresse\n";

$reset = ['action'=>'reset','token'=>$token,'password'=>$new,'password_confirmation'=>$new];
callApi($reset + ['email'=>'owner@example.org'], 422, 'invalid_fields', route:RESET);
callApi(['password'=>str_repeat('é',14)] + $reset, 422, 'invalid_password', route:RESET);
callApi(['password'=>str_repeat('x',129)] + $reset, 422, 'invalid_password', route:RESET);
callApi(['password_confirmation'=>trim($new)] + $reset, 422, 'password_mismatch', route:RESET);
$db->exec("UPDATE accounts SET status='suspended' WHERE id=$id");
callApi($reset, 410, 'invalid_reset', route:RESET);
$db->exec("UPDATE accounts SET status='active' WHERE id=$id");

// Une date future empêche la révocation (ck_sessions_dates) en fin de transaction.
$db->exec("INSERT INTO account_sessions(account_id,token_hash,created_at,expires_at)
    VALUES ($id, RANDOM_BYTES(32), UTC_TIMESTAMP(6)+INTERVAL 1 DAY, UTC_TIMESTAMP(6)+INTERVAL 2 DAY)");
$futureId = (int) $db->lastInsertId();
callApi($reset, 503, 'service_unavailable', cookie:$first, route:RESET);
$db->exec("DELETE FROM account_sessions WHERE id=$futureId AND account_id=$id");
check(password_verify($old, $db->query("SELECT password_hash FROM accounts WHERE id=$id")->fetchColumn()), 'mot de passe préservé');
callApi($inspect, 200, route:RESET);
foreach ([$first,$second] as $cookie) {
    check(callApi(null, 200, cookie:$cookie, route:'session.php') === $user, 'session préservée');
}
echo "OK confirmation, suspension et annulation de toute la transaction en cas de panne\n";

check(callApi($reset, 200, cookie:$first, route:RESET, clearCookie:true) === ['status'=>'reset'], 'réinitialisation');
callApi($reset, 410, 'invalid_reset', route:RESET);
callApi($inspect, 410, 'invalid_reset', route:RESET);
foreach ([$first,$second] as $cookie) {
    check(callApi(null, 200, cookie:$cookie, route:'session.php') === ['authenticated'=>false,'user'=>null], 'appareil déconnecté');
}
check($db->query("SELECT COUNT(*) FROM account_sessions WHERE account_id=$id AND revoked_at IS NULL")->fetchColumn() === 0, 'aucune reconnexion automatique');
callApi($login, 401, 'invalid_credentials', route:'auth.php');
[$again] = callApi(['password'=>$new] + $login, 200, route:'auth.php');
check($again === $user, 'nouveau mot de passe reconnu');
callApi(null, 200, cookie:$adminToken, route:'admin-invitations.php');
echo "OK usage unique, déconnexion de tous les appareils du titulaire et reconnexion avec le nouveau mot de passe\n";

$other = 'later@example.org';
$insert->execute([$other, hashAccountPassword($old)]);
$otherId = (int) $db->lastInsertId();
$db->exec("INSERT INTO account_profiles(account_id,nickname) VALUES ($otherId,'Paul')");
$expired = requestLink($other, $other);
$db->exec("UPDATE password_reset_tokens SET created_at=UTC_TIMESTAMP(6)-INTERVAL 30 MINUTE,
    expires_at=UTC_TIMESTAMP(6) WHERE account_id=$otherId");
callApi(['token'=>$expired] + $reset, 410, 'invalid_reset', route:RESET);
$replaced = requestLink($other, $other);
$latest = requestLink($other, $other);
callApi(['token'=>$replaced] + $reset, 410, 'invalid_reset', route:RESET);
check($db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE account_id=$otherId AND revoked_at IS NOT NULL")->fetchColumn() === 2, 'anciens liens révoqués');
callApi(['token'=>$latest] + $reset, 200, cookie:$adminToken, route:RESET);
callApi(null, 200, cookie:$adminToken, route:'admin-invitations.php');
echo "OK expiration, remplacement et préservation de la session d’un autre compte\n";

$raceAddress = 'concurrent@example.org';
$insert->execute([$raceAddress, hashAccountPassword($old)]);
$raceId = (int) $db->lastInsertId();
$raceToken = requestLink($raceAddress, $raceAddress);
$statuses = concurrentPosts($db, "SELECT id FROM accounts WHERE id=$raceId FOR UPDATE",
    RESET, ['token'=>$raceToken] + $reset);
check($statuses === [200,410], 'une seule réinitialisation concurrente');
check(password_verify($new, $db->query("SELECT password_hash FROM accounts WHERE id=$raceId")->fetchColumn()), 'nouvelle empreinte');
requestLink('unknown-again@example.org', null);
callApi(['email'=>'quota@example.org'] + $request, 429, 'rate_limited', route:RESET);
echo "OK validation simultanée, un seul succès et limitation des demandes par réseau\n";
