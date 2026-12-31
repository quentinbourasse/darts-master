<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;

require_once __DIR__ . '/Database.php';

const SESSION_COOKIE = '__Host-darts_session';

/** Crée la session dans la transaction de l'appelant. */
function createSession(PDO $db, int $accountId): string
{
    $token = bin2hex(random_bytes(32));
    $stmt = $db->prepare('INSERT INTO account_sessions (account_id, token_hash, expires_at)
        VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL 1 DAY)');
    $stmt->execute([$accountId, hash('sha256', $token, true)]);
    return $token;
}

/** Une valeur nulle expire le cookie sur le même chemin que lors de la création. */
function sendSessionCookie(?string $token): void
{
    setcookie(SESSION_COOKIE, $token ?? '', [
        'expires' => $token === null ? 1 : 0,
        'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function sessionHash(): ?string
{
    $token = $_COOKIE[SESSION_COOKIE] ?? null;
    return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token)
        ? hash('sha256', $token, true) : null;
}

function logout(): void
{
    $hash = sessionHash();
    if ($hash !== null) {
        // Révoquer aussi une session suspendue, même si sessionAccount() ne la reconnaît plus.
        $stmt = connectApiDatabase()->prepare('UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6)
            WHERE token_hash=? AND revoked_at IS NULL');
        $stmt->execute([$hash]);
    }
    sendSessionCookie(null);
}

/** @return array{nickname: string, role: string}|null */
function currentUser(): ?array
{
    $account = sessionAccount();
    return $account === null ? null : ['nickname' => $account['nickname'], 'role' => $account['role']];
}

/** Identité interne uniquement. Ne pas exposer l'identifiant sur la route session. */
function sessionAccount(?PDO $db = null): ?array
{
    $hash = sessionHash();
    if ($hash === null) {
        return null;
    }

    $db ??= connectApiDatabase();
    $statement = $db->prepare(<<<'SQL'
        SELECT a.id, p.nickname, a.role
        FROM account_sessions AS s
        JOIN accounts AS a ON a.id = s.account_id
        JOIN account_profiles AS p ON p.account_id = a.id
        WHERE s.token_hash = ?
          AND s.revoked_at IS NULL
          AND s.expires_at > UTC_TIMESTAMP(6)
          AND a.status = 'active'
          AND a.email_verified_at IS NOT NULL
        SQL);
    $statement->execute([$hash]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);
    return $user === false ? null : $user;
}
