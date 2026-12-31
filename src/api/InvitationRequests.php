<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use RuntimeException;

require_once __DIR__ . '/Database.php';

function trimInvitationField(string $text): string
{
    return preg_replace('/\A\s+|\s+\z/u', '', $text);
}

/** @return array{email: string, first_name: string, message: ?string}|null */
function invitationFields(mixed $body): ?array
{
    if (!is_object($body) || array_diff(array_keys((array) $body), ['email', 'first_name', 'message'])
        || !is_string($body->email ?? null) || !is_string($body->first_name ?? null)
        || (isset($body->message) && !is_string($body->message))) {
        return null;
    }

    $email = trimInvitationField($body->email);
    $name = trimInvitationField($body->first_name);
    $message = trimInvitationField($body->message ?? '');
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}]{1,80}\z/u', $name)
        || !preg_match('/\p{L}/u', $name)
        || !preg_match('/\A.{0,500}\z/us', $message)
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)) {
        return null;
    }
    return ['email' => $email, 'first_name' => $name, 'message' => $message === '' ? null : $message];
}

// Fenêtre fixe de dix minutes, partagée entre les processus PHP de la bêta.
// Le fichier privé est renouvelé au premier appel de la fenêtre suivante.
function invitationRetryAfter(string $address): int
{
    $file = fopen(dirname(__DIR__) . '/invitation-requests.rate', 'c+');
    if ($file === false) {
        throw new RuntimeException('Compteur indisponible.');
    }
    try {
        if (!flock($file, LOCK_EX)) {
            throw new RuntimeException('Compteur verrouillé.');
        }
        $now = time();
        $raw = stream_get_contents($file);
        $state = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (($state['until'] ?? 0) <= $now) {
            $state = ['until' => $now + 600, 'salt' => bin2hex(random_bytes(16)), 'hits' => []];
        }
        $key = hash_hmac('sha256', $address, $state['salt']);
        $count = $state['hits'][$key] ?? 0;
        if ($count >= 10 || ($count === 0 && count($state['hits']) >= 1000)) {
            return $state['until'] - $now;
        }
        $state['hits'][$key] = $count + 1;
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
            throw new RuntimeException('Écriture du compteur impossible.');
        }
        return 0;
    } finally {
        fclose($file);
    }
}

/** @param array{email: string, first_name: string, message: ?string} $fields */
function requestInvitation(array $fields): void
{
    $db = connectApiDatabase();
    // L'index uq_requests_pending arbitre aussi deux soumissions simultanées.
    // Ne jamais écraser le prénom ou le message de la demande d'origine.
    $statement = $db->prepare(<<<'SQL'
        INSERT INTO invitation_requests (email, first_name, message)
        SELECT ?, ?, ?
        WHERE NOT EXISTS (SELECT 1 FROM accounts WHERE email_key = LOWER(?))
          AND NOT EXISTS (
              SELECT 1 FROM invitations
              WHERE email_key = LOWER(?) AND open_slot = 1
                AND (sent_at IS NULL OR expires_at > UTC_TIMESTAMP(6))
          )
        ON DUPLICATE KEY UPDATE id = id
        SQL);
    $statement->execute([
        $fields['email'], $fields['first_name'], $fields['message'], $fields['email'], $fields['email'],
    ]);
}
