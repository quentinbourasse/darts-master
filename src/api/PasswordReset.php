<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Password.php';
require_once __DIR__ . '/Mailer.php';

final class PasswordResetError extends RuntimeException
{
}

function sendResetMail(string $email, #[\SensitiveParameter] string $token): void
{
    $template = file_get_contents(__DIR__ . '/mail/password-reset.html');
    if ($template === false || !str_contains($template, '{{link}}')) {
        throw new RuntimeException('Modèle de récupération incomplet.');
    }
    $link = 'https://darts-master.fr/#mot-de-passe/' . $token;
    $mail = accountMailer($email);
    $mail->Subject = 'Réinitialisez votre mot de passe Darts Master';
    $mail->Body = str_replace('{{link}}', htmlspecialchars($link, ENT_QUOTES, 'UTF-8'), $template);
    $mail->AltBody = "Darts Master · Mot de passe oublié ?\n\n"
        . "Choisissez votre nouveau mot de passe avec ce lien personnel, valable 30 minutes et utilisable une seule fois.\n"
        . "$link\n\nSi vous n’avez pas fait cette demande, ignorez cet e-mail et ne partagez pas le lien.";
    $mail->send();
}

function requestPasswordReset(PDO $db, string $email): void
{
    $stmt = $db->prepare("SELECT id,email,password_hash FROM accounts
        WHERE email_key=LOWER(?) AND status='active' AND email_verified_at IS NOT NULL");
    $stmt->execute([$email]);
    $account = $stmt->fetch();
    if (!$account) {
        return;
    }

    // Aucun verrou pendant le dialogue SMTP. Un refus ne supprime pas le lien précédent.
    $token = bin2hex(random_bytes(32));
    sendResetMail($account['email'], $token);

    $db->beginTransaction();
    try {
        // Une réinitialisation terminée pendant l'envoi doit rester prioritaire.
        $stmt = $db->prepare("SELECT email,password_hash FROM accounts
            WHERE id=? AND status='active' AND email_verified_at IS NOT NULL FOR UPDATE");
        $stmt->execute([$account['id']]);
        $current = $stmt->fetch();
        if (!$current || $current['email'] !== $account['email']
            || !hash_equals($account['password_hash'], $current['password_hash'])) {
            $db->rollBack();
            return;
        }
        $stmt = $db->prepare('UPDATE password_reset_tokens SET revoked_at=UTC_TIMESTAMP(6)
            WHERE account_id=? AND open_slot=1');
        $stmt->execute([$account['id']]);
        $stmt = $db->prepare('INSERT INTO password_reset_tokens (account_id,token_hash,expires_at)
            VALUES (?,?,UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE)');
        $stmt->execute([$account['id'], hash('sha256', $token, true)]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function passwordReset(PDO $db, #[\SensitiveParameter] array $input): array
{
    $action = $input['action'] ?? null;
    $allowed = match ($action) {
        'inspect' => ['action','token'],
        'reset' => ['action','token','password','password_confirmation'],
        default => throw new PasswordResetError('invalid_fields', 422),
    };
    if (array_diff(array_keys($input), $allowed)) {
        throw new PasswordResetError('invalid_fields', 422);
    }
    $token = $input['token'] ?? null;
    if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        throw new PasswordResetError('invalid_reset', 410);
    }
    $hash = hash('sha256', $token, true);
    $stmt = $db->prepare("SELECT t.account_id FROM password_reset_tokens t
        JOIN accounts a ON a.id=t.account_id
        WHERE t.token_hash=? AND t.open_slot=1 AND t.created_at<=UTC_TIMESTAMP(6)
          AND t.expires_at>UTC_TIMESTAMP(6) AND a.status='active' AND a.email_verified_at IS NOT NULL");
    $stmt->execute([$hash]);
    $accountId = $stmt->fetchColumn();
    if (!$accountId) {
        throw new PasswordResetError('invalid_reset', 410);
    }
    if ($action === 'inspect') {
        return ['status' => 'valid'];
    }
    $issue = passwordIssue($input['password'] ?? null, $input['password_confirmation'] ?? null);
    if ($issue !== null) {
        throw new PasswordResetError($issue, 422);
    }

    $passwordHash = hashAccountPassword($input['password']);
    $db->beginTransaction();
    try {
        // Même ordre de verrouillage que pour la connexion et l'émission d'un lien.
        $stmt = $db->prepare("SELECT id FROM accounts WHERE id=? AND status='active'
            AND email_verified_at IS NOT NULL FOR UPDATE");
        $stmt->execute([$accountId]);
        if (!$stmt->fetchColumn()) {
            throw new PasswordResetError('invalid_reset', 410);
        }
        $stmt = $db->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP(6)
            WHERE account_id=? AND token_hash=? AND open_slot=1
              AND created_at<=UTC_TIMESTAMP(6) AND expires_at>UTC_TIMESTAMP(6)');
        $stmt->execute([$accountId, $hash]);
        if ($stmt->rowCount() !== 1) {
            throw new PasswordResetError('invalid_reset', 410);
        }

        $stmt = $db->prepare('UPDATE accounts SET password_hash=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?');
        $stmt->execute([$passwordHash, $accountId]);
        $clearCookie = false;
        $cookie = sessionHash();
        if ($cookie !== null) {
            $stmt = $db->prepare('SELECT 1 FROM account_sessions WHERE account_id=? AND token_hash=?');
            $stmt->execute([$accountId, $cookie]);
            $clearCookie = (bool) $stmt->fetchColumn();
        }
        $stmt = $db->prepare('UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6)
            WHERE account_id=? AND revoked_at IS NULL');
        $stmt->execute([$accountId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    if ($clearCookie) {
        sendSessionCookie(null);
    }
    return ['status' => 'reset'];
}
