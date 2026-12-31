<?php

declare(strict_types=1);

namespace DartsMaster\Api;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/RateLimit.php';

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

function invitationRetryAfter(string $address): int
{
    return retryAfter('invitation-requests', $address, 10);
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
