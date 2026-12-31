<?php

declare(strict_types=1);

use DartsMaster\Api\InvitationError;
use function DartsMaster\Api\checkRecipient;
use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\deliverInvitation;

// À installer uniquement dans darts-private, à côté du dossier api.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
require_once __DIR__ . '/api/Database.php';
require_once __DIR__ . '/api/Invitations.php';

function inviteOwner(PDO $db, string $email): array
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token, true);
    $db->beginTransaction();
    try {
        $row = $db->query('SELECT id,email,open_slot,expires_at > UTC_TIMESTAMP(6) AS active
            FROM invitations WHERE bootstrap_slot=1 FOR UPDATE')->fetch();
        if ($db->query("SELECT 1 FROM accounts WHERE role='admin' LIMIT 1")->fetchColumn()) {
            throw new InvitationError('admin_exists');
        }
        checkRecipient($db, $email);
        if ($row === false) {
            $stmt = $db->prepare("INSERT INTO invitations (kind,email,token_hash) VALUES ('bootstrap_admin',?,?)");
            $stmt->execute([$email, $hash]);
            $id = (int) $db->lastInsertId();
        } else {
            // Après un échec ou une expiration, conserver strictement le destinataire d'origine.
            if ($row['email'] !== $email || !$row['open_slot'] || $row['active']) {
                throw new InvitationError('bootstrap_locked');
            }
            $id = (int) $row['id'];
            $stmt = $db->prepare('UPDATE invitations SET token_hash=?, sent_at=NULL WHERE id=?');
            $stmt->execute([$hash, $id]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return deliverInvitation($db, $id, $email, $token);
}

$path = __DIR__ . '/admin-email.txt';
$file = @fopen($path, 'rb');
if (!$file || !flock($file, LOCK_EX | LOCK_NB)) {
    exit(0);
}
try {
    $email = trim(preg_replace('/^\xEF\xBB\xBF/', '', stream_get_contents($file, 512)));
    if (!feof($file) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvitationError('invalid_email');
    }
    if (!defined('PASSWORD_ARGON2ID') || !extension_loaded('intl')) {
        throw new InvitationError('missing_registration_extensions');
    }
    $db = connectApiDatabase();
    // Consommer la commande avant tout envoi, même en cas de refus SMTP.
    if (!unlink($path)) {
        throw new InvitationError('command_unavailable');
    }
    $result = inviteOwner($db, $email);
    echo $result['status'] . PHP_EOL;
    exit($result['status'] === 'sent' ? 0 : 1);
} catch (InvitationError $e) {
    echo $e->getMessage() . PHP_EOL;
    exit(1);
} catch (Throwable) {
    echo "service_unavailable\n";
    exit(1);
}
