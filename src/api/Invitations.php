<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/InvitationMail.php';

// Seuls les codes publics constants de cette classe sont renvoyés au client.
final class InvitationError extends RuntimeException
{
}

function invitationList(PDO $db, string $view, ?int $before): array
{
    $sql = match ($view) {
        'requests' => "SELECT id, email, first_name, message, status, requested_at, reviewed_at
                       FROM invitation_requests WHERE 1=1",
        'invitations' => "SELECT id, request_id, email, created_at, sent_at, expires_at,
                         CASE WHEN used_at IS NOT NULL THEN 'used'
                              WHEN revoked_at IS NOT NULL THEN 'revoked'
                              WHEN sent_at IS NULL THEN 'unsent'
                              WHEN expires_at <= UTC_TIMESTAMP(6) THEN 'expired'
                              ELSE 'active' END AS status
                         FROM invitations WHERE kind='player'",
        default => throw new InvitationError('invalid_fields', 422),
    };
    if ($before !== null) {
        $sql .= ' AND id < ?';
    }
    $stmt = $db->prepare($sql . ' ORDER BY id DESC LIMIT 51');
    $stmt->execute($before === null ? [] : [$before]);
    $rows = $stmt->fetchAll();
    $next = null;
    if (count($rows) > 50) {
        array_pop($rows);
        $next = $rows[49]['id'];
    }
    return ['items' => $rows, 'next_before' => $next];
}

function reviewRequest(PDO $db, int $id, int $adminId, string $status): string
{
    $stmt = $db->prepare("SELECT email FROM invitation_requests WHERE id=? AND status='pending' FOR UPDATE");
    $stmt->execute([$id]);
    $email = $stmt->fetchColumn();
    if ($email === false) {
        throw new InvitationError('request_not_pending', 409);
    }
    $stmt = $db->prepare('UPDATE invitation_requests SET status=?, reviewed_at=UTC_TIMESTAMP(6),
                          reviewed_by=? WHERE id=?');
    $stmt->execute([$status, $adminId, $id]);
    return $email;
}

function checkRecipient(PDO $db, string $email): void
{
    $stmt = $db->prepare('SELECT 1 FROM accounts WHERE email_key=LOWER(?)');
    $stmt->execute([$email]);
    if ($stmt->fetchColumn()) {
        throw new InvitationError('account_exists', 409);
    }
}

function createPlayerInvitation(PDO $db, int $adminId, ?int $requestId, string $email, string $hash): int
{
    checkRecipient($db, $email);
    if ($requestId === null) {
        $stmt = $db->prepare('SELECT 1 FROM invitation_requests WHERE email_key=LOWER(?) AND pending_slot=1');
        $stmt->execute([$email]);
        if ($stmt->fetchColumn()) {
            throw new InvitationError('request_pending', 409);
        }
    }

    // Une ligne expirée conserve sa réservation unique jusqu'à sa révocation.
    $stmt = $db->prepare("UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6)
        WHERE email_key=LOWER(?) AND open_slot=1 AND kind='player' AND expires_at<=UTC_TIMESTAMP(6)");
    $stmt->execute([$email]);
    $stmt = $db->prepare('INSERT INTO invitations (request_id,email,invited_by,token_hash) VALUES (?,?,?,?)');
    try {
        $stmt->execute([$requestId, $email, $adminId, $hash]);
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062) {
            throw new InvitationError('invitation_exists', 409);
        }
        throw $error;
    }
    return (int) $db->lastInsertId();
}

function manageInvitation(PDO $db, int $adminId, array $input): array
{
    $action = $input['action'] ?? null;
    if ($action === 'invite') {
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        if (count($input) !== 2 || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvitationError('invalid_fields', 422);
        }
    } elseif (in_array($action, ['approve', 'reject', 'revoke', 'resend'], true)
        && count($input) === 2 && is_int($input['id'] ?? null) && $input['id'] > 0) {
        $id = $input['id'];
    } else {
        throw new InvitationError('invalid_fields', 422);
    }

    $db->beginTransaction();
    try {
        if ($action === 'reject') {
            reviewRequest($db, $id, $adminId, 'rejected');
            $db->commit();
            return ['status' => 'rejected'];
        }
        if ($action === 'revoke') {
            $stmt = $db->prepare("UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6)
                WHERE id=? AND kind='player' AND open_slot=1");
            $stmt->execute([$id]);
            if ($stmt->rowCount() !== 1) {
                throw new InvitationError('invitation_not_open', 409);
            }
            $db->commit();
            return ['status' => 'revoked'];
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token, true);
        if ($action === 'resend') {
            $stmt = $db->prepare("SELECT email FROM invitations
                WHERE id=? AND kind='player' AND open_slot=1 FOR UPDATE");
            $stmt->execute([$id]);
            $email = $stmt->fetchColumn();
            if ($email === false) {
                throw new InvitationError('invitation_not_open', 409);
            }
            checkRecipient($db, $email);
            $stmt = $db->prepare('UPDATE invitations SET token_hash=?, sent_at=NULL WHERE id=?');
            $stmt->execute([$hash, $id]);
        } else {
            $requestId = null;
            if ($action === 'approve') {
                $requestId = $id;
                $email = reviewRequest($db, $requestId, $adminId, 'accepted');
            }
            $id = createPlayerInvitation($db, $adminId, $requestId, $email, $hash);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }

    return deliverInvitation($db, $id, $email, $token);
}

function deliverInvitation(PDO $db, int $id, string $email, string $token): array
{
    // Aucun verrou SQL pendant le dialogue SMTP. Un échec laisse la ligne
    // non envoyée et permet un renvoi explicite sur le même identifiant.
    try {
        sendInvitationMail($email, $token);
    } catch (Throwable) {
        return ['status' => 'unsent', 'invitation_id' => $id];
    }

    // Une révocation ou un autre renvoi intervenu entre-temps reste prioritaire.
    $stmt = $db->prepare('UPDATE invitations SET sent_at=UTC_TIMESTAMP(6)
        WHERE id=? AND token_hash=? AND open_slot=1 AND sent_at IS NULL');
    $stmt->execute([$id, hash('sha256', $token, true)]);
    if ($stmt->rowCount() !== 1) {
        throw new InvitationError('invitation_changed', 409);
    }
    return ['status' => 'sent', 'invitation_id' => $id];
}
