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

function callAdmin(?string $cookie, ?array $payload, int $status, string $query = '',
                   string $origin = 'https://darts-master.fr', bool $customHeader = true): array
{
    $headers = ['Content-Type: application/json', "Origin: $origin"];
    if ($customHeader) {
        $headers[] = 'X-Darts-Admin: 1';
    }
    if ($cookie !== null) {
        $headers[] = "Cookie: __Host-darts_session=$cookie";
    }
    $context = stream_context_create(['http' => [
        'method' => $payload === null ? 'GET' : 'POST',
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'header' => $headers, 'ignore_errors' => true, 'timeout' => 15, 'follow_location' => 0,
    ]]);
    $body = file_get_contents("http://127.0.0.1:8082/api/admin-invitations.php$query", false, $context);
    check(str_contains($http_response_header[0], " $status "), ($payload['action'] ?? 'liste') . " HTTP attendu $status, reçu " . $http_response_header[0]);
    check(in_array('cache-control: no-store', array_map('strtolower', $http_response_header), true), 'cache');
    check(!preg_match('/token_hash|fiction|#inscription|[a-f0-9]{64}/', $body), 'secret absent');
    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

function delivery(string $email, int $count, string $hash): void
{
    $messages = file('/tmp/deliveries');
    check(count($messages) === $count, 'nombre de messages');
    [$to, $body] = json_decode(end($messages), true, flags: JSON_THROW_ON_ERROR);
    check($to === $email && str_contains($body, 'noreply@darts-master.fr'), 'enveloppe');
    check(str_contains($body, 'Content-ID: <darts-banner>'), 'bandeau intégré');
    foreach (['plain', 'html'] as $type) {
        check((bool) preg_match("~Content-Type: text/$type;[^\r\n]*\r\nContent-Transfer-Encoding: base64\r\n\r\n([a-z0-9+/=\r\n]+)~i", $body, $parts), "partie $type");
        $content = base64_decode($parts[1], true);
        check((bool) preg_match('~https://darts-master.fr/#inscription/([a-f0-9]{64})~', $content, $link), "lien $type");
        check(hash('sha256', $link[1], true) === $hash, "empreinte $type");
        check(str_contains($content, '7 jours'), "validité $type");
        if ($type === 'html') {
            check(str_contains($content, 'cid:darts-banner') && str_contains($content, 'href="' . $link[0] . '"'), 'bouton et visuel');
        }
    }
}

function invitation(PDO $db, int $id): array
{
    $stmt = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND,sent_at,expires_at) AS validity FROM invitations WHERE id=?');
    $stmt->execute([$id]);
    return $stmt->fetch();
}

check(gethostbyname('smtp.mail.ovh.net') === '127.0.0.1', 'SMTP en boucle locale');
for ($i = 0; $i < 100; $i++) {
    if (is_file('/tmp/smtp-ready') && ($socket = @fsockopen('127.0.0.1', 8082, timeout: 1))) {
        fclose($socket);
        break;
    }
    usleep(50000);
}
$db = connectDatabase('/app/darts-private/database.json');
check($db->query('SELECT DATABASE()')->fetchColumn() === 'darts_session_test', 'base isolée');
$db->exec("UPDATE accounts SET status='active' WHERE id=1");
$player = bin2hex(random_bytes(32));
$admin = bin2hex(random_bytes(32));
$insert = $db->prepare('INSERT INTO account_sessions(account_id,token_hash,expires_at)
                       VALUES (?,?,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR)');
$insert->execute([1, hash('sha256', $player, true)]);
$insert->execute([2, hash('sha256', $admin, true)]);
$db->exec("INSERT INTO invitations(email,kind,token_hash) VALUES ('owner@example.org','bootstrap_admin',REPEAT('b',32))");
$bootstrap = (int) $db->lastInsertId();
$direct = ['action'=>'invite','email'=>'direct@example.org'];
callAdmin(null, null, 401);
callAdmin($player, null, 403);
callAdmin($player, $direct, 403);
callAdmin($admin, $direct, 403, origin: 'https://other.example.org');
callAdmin($admin, $direct, 403, customHeader: false);
callAdmin($admin, $direct + ['role'=>'admin'], 422);
callAdmin($admin, ['action'=>'invite','email'=>'bad'], 422);
callAdmin($admin, ['action'=>'invite','email'=>'PLAYER@example.org'], 409);
callAdmin($admin, ['action'=>'resend','id'=>$bootstrap], 409);
callAdmin($admin, ['action'=>'revoke','id'=>$bootstrap], 409);
check(!is_file('/tmp/deliveries'), 'aucun envoi non autorisé');
echo "OK droits, origine, champs et protection de l’invitation initiale\n";

$requests = callAdmin($admin, null, 200)['items'];
$lea = array_find($requests, fn ($item) => $item['email'] === 'lea@example.org');
check($lea['first_name'] === 'Léa-Marie' && str_contains($lea['message'], '🎯'), 'demande complète');
callAdmin($admin, ['action'=>'invite','email'=>$lea['email']], 409);
$reject = ['action'=>'reject','id'=>$requests[0]['id']];
check(callAdmin($admin, $reject, 200)['status'] === 'rejected', 'refus');
callAdmin($admin, $reject, 409);
check(!is_file('/tmp/deliveries'), 'refus sans envoi');
$approve = ['action'=>'approve','id'=>$lea['id']];
callAdmin($admin, $approve + ['email'=>'other@example.org'], 422);
$result = callAdmin($admin, $approve, 200);
$id = $result['invitation_id'];
$first = invitation($db, $id);
check($first['request_id'] === $lea['id'] && $first['invited_by'] === 2 && $first['validity'] === 604800, 'lien demande / invitation / durée');
check($db->query("SELECT reviewed_by FROM invitation_requests WHERE email='lea@example.org' AND status='accepted'")->fetchColumn() === 2, 'approbation administrateur');
delivery($lea['email'], 1, $first['token_hash']);
callAdmin($admin, $approve, 409);
callAdmin($admin, ['action'=>'invite','email'=>'LEA@example.org'], 409);
echo "OK liste, refus, approbation, doublons et courriel HTML/texte via TLS\n";

$resend = ['action'=>'resend','id'=>$id];
callAdmin($admin, $resend, 200);
$second = invitation($db, $id);
check($first['token_hash'] !== $second['token_hash'] && $second['validity'] === 604800, 'renouvellement');
delivery($lea['email'], 2, $second['token_hash']);
callAdmin($admin, ['action'=>'revoke','id'=>$id], 200);
check(invitation($db, $id)['revoked_at'] !== null, 'révocation');
callAdmin($admin, $resend, 409);
echo "OK nouveau lien et révocation\n";

touch('/tmp/reject-next');
$failed = callAdmin($admin, $direct, 502);
$failedId = $failed['invitation_id'];
$unsent = invitation($db, $failedId);
check($failed['status'] === 'unsent' && $unsent['sent_at'] === null && $unsent['expires_at'] === null, 'échec SMTP');
callAdmin($admin, ['action'=>'resend','id'=>$failedId], 200);
$recovered = invitation($db, $failedId);
check($unsent['token_hash'] !== $recovered['token_hash'] && $recovered['validity'] === 604800, 'reprise');
delivery($direct['email'], 3, $recovered['token_hash']);
$list = callAdmin($admin, null, 200, '?view=invitations')['items'];
check(count($list) === 3 && $list[0]['status']==='active' && $list[1]['status']==='revoked', 'liste des invitations');
check(!in_array('owner@example.org', array_column($list,'email'), true), 'invitation initiale masquée');
echo "OK invitation directe, panne SMTP, reprise sur la même ligne et états\n";

// Simuler la consommation par la future inscription, puis une invitation expirée.
$db->exec("INSERT INTO accounts(email,password_hash,email_verified_at)
    VALUES ('direct@example.org','test',UTC_TIMESTAMP(6))");
$db->exec("UPDATE invitations SET accepted_by=LAST_INSERT_ID(),used_at=UTC_TIMESTAMP(6) WHERE id=$failedId");
callAdmin($admin, ['action'=>'resend','id'=>$failedId], 409);
callAdmin($admin, ['action'=>'revoke','id'=>$failedId], 409);
$db->exec("INSERT INTO invitations(email,invited_by,created_at,sent_at,token_hash)
    VALUES ('late@example.org',2,UTC_TIMESTAMP()-INTERVAL 8 DAY,UTC_TIMESTAMP()-INTERVAL 8 DAY,REPEAT('l',32))");
$late = (int) $db->lastInsertId();
$list = callAdmin($admin, null, 200, '?view=invitations')['items'];
check($list[0]['status'] === 'expired' && $list[1]['status'] === 'used', 'états expiré et utilisé');
callAdmin($admin, ['action'=>'resend','id'=>$late], 200);
$renewed = invitation($db, $late);
check($renewed['validity'] === 604800 && $renewed['expires_at'] > gmdate('Y-m-d H:i:s'), 'nouvelle échéance');
delivery('late@example.org', 4, $renewed['token_hash']);
echo "OK lien utilisé bloqué et renouvellement après expiration\n";

$db->exec("INSERT INTO invitation_requests(email,first_name) VALUES ('direct@example.org','Demo')");
$conflict = (int) $db->lastInsertId();
callAdmin($admin, ['action'=>'approve','id'=>$conflict], 409);
check($db->query("SELECT status FROM invitation_requests WHERE id=$conflict")->fetchColumn() === 'pending', 'annulation de la décision');
$db->exec("UPDATE accounts SET status='suspended' WHERE id=2");
callAdmin($admin, null, 401);
callAdmin($admin, ['action'=>'resend','id'=>$late], 401);
check(count(file('/tmp/deliveries')) === 4, 'aucun envoi supplémentaire');
echo "OK conflit annulé et administrateur suspendu\n";
