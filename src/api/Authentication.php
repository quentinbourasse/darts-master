<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use Throwable;

require_once __DIR__ . '/Session.php';

// Empreinte d'une valeur aléatoire jetée à la génération. Même coût que l'inscription.
// Les comptes inconnus ou suspendus passent également par password_verify.
const DUMMY_LOGIN_HASH = '$argon2id$v=19$m=19456,t=2,p=1$QUM3RGxFeDFudTRUSTVZeQ$TIPSMZCSNRLIO+UHUFRufoPSLOzbiBCeO43BRbXmo14';

/** @return array{nickname: string, role: string}|null */
function login(PDO $db, string $email, #[\SensitiveParameter] string $password): ?array
{
    if (!defined('PASSWORD_ARGON2ID')) {
        throw new \RuntimeException('Argon2id indisponible.');
    }
    $stmt = $db->prepare("SELECT id,password_hash FROM accounts
        WHERE email_key=LOWER(?) AND status='active' AND email_verified_at IS NOT NULL");
    $stmt->execute([$email]);
    $account = $stmt->fetch();
    $verified = password_verify($password, $account['password_hash'] ?? DUMMY_LOGIN_HASH);
    if (!$verified || !$account) {
        return null;
    }

    // Le calcul Argon2id se fait sans verrou. Recontrôler l'identité, le mot de
    // passe et l'état sous verrou en cas de réinitialisation ou de suspension.
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT a.password_hash,p.nickname,a.role
            FROM accounts a JOIN account_profiles p ON p.account_id=a.id
            WHERE a.id=? AND a.email_key=LOWER(?) AND a.status='active'
              AND a.email_verified_at IS NOT NULL FOR UPDATE");
        $stmt->execute([$account['id'], $email]);
        $current = $stmt->fetch();
        if (!$current || !hash_equals($account['password_hash'], $current['password_hash'])) {
            $db->rollBack();
            return null;
        }
        $session = createSession($db, (int) $account['id']);
        $stmt = $db->prepare('UPDATE accounts SET last_login_at=UTC_TIMESTAMP(6) WHERE id=?');
        $stmt->execute([$account['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    sendSessionCookie($session);
    return ['nickname' => $current['nickname'], 'role' => $current['role']];
}
