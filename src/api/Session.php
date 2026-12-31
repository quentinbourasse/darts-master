<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;

require_once __DIR__ . '/Database.php';

const SESSION_COOKIE = '__Host-darts_session';

/** @return array{nickname: string, role: string}|null */
function currentUser(): ?array
{
    $token = $_COOKIE[SESSION_COOKIE] ?? null;
    if (!is_string($token) || preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
        return null;
    }

    $db = connectApiDatabase();
    $statement = $db->prepare(<<<'SQL'
        SELECT p.nickname, a.role
        FROM account_sessions AS s
        JOIN accounts AS a ON a.id = s.account_id
        JOIN account_profiles AS p ON p.account_id = a.id
        WHERE s.token_hash = ?
          AND s.revoked_at IS NULL
          AND s.expires_at > UTC_TIMESTAMP(6)
          AND a.status = 'active'
          AND a.email_verified_at IS NOT NULL
        SQL);
    $statement->execute([hash('sha256', $token, true)]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);
    return $user === false ? null : $user;
}
