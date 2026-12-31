<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use PDOException;
use Throwable;

require_once __DIR__ . '/Registration.php';

final class ProfileError extends \RuntimeException
{
}

function avatarPath(string $key): string
{
    if (!preg_match('/\A[0-9a-f]{32}\.jpg\z/', $key)) {
        throw new \RuntimeException('Référence de photo invalide.');
    }
    return dirname(__DIR__) . '/avatars/' . $key;
}

function readProfile(PDO $db, int $id, bool $lock = false): array
{
    // Verrouiller le compte avant sa session, comme pour le remplacement du mot de passe.
    $sql = <<<'SQL'
        SELECT a.email,a.role,a.updated_at,a.created_at,p.nickname,p.country_code,p.avatar_key,p.visibility,
            IF(p.nickname_changed_at + INTERVAL 30 DAY > UTC_TIMESTAMP(6),
                p.nickname_changed_at + INTERVAL 30 DAY,NULL) AS next_change
        FROM accounts a JOIN account_profiles p ON p.account_id=a.id
        WHERE a.id=? AND a.status='active' AND a.email_verified_at IS NOT NULL
        SQL;
    $suffix = $lock ? ' FOR UPDATE' : '';
    $stmt = $db->prepare($sql . $suffix);
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $stmt = $db->prepare('SELECT 1 FROM account_sessions WHERE account_id=? AND token_hash=?
        AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)' . $suffix);
    $stmt->execute([$id, sessionHash()]);
    if (!$row || !$stmt->fetchColumn()) {
        throw new ProfileError('session_expired', 401);
    }
    // Une ancienne fiche, y compris après un changement de compte, ne peut pas écraser la nouvelle.
    $row['version'] = substr(hash('sha256', json_encode([$id, $row['updated_at'], $row['nickname'],
        $row['country_code'], $row['avatar_key']], JSON_THROW_ON_ERROR)), 0, 32);
    return $row;
}

function profileResponseData(array $row): array
{
    $photo = null;
    if ($row['avatar_key'] !== null) {
        $bytes = @file_get_contents(avatarPath($row['avatar_key']));
        if ($bytes !== false && $bytes !== '') {
            $photo = 'data:image/jpeg;base64,' . base64_encode($bytes);
        }
    }
    return [
        'email' => $row['email'], 'nickname' => $row['nickname'], 'role' => $row['role'],
        'country_code' => $row['country_code'], 'visibility' => $row['visibility'],
        'created_at' => str_replace(' ', 'T', $row['created_at']) . 'Z',
        'nickname_available_at' => $row['next_change'] ? str_replace(' ', 'T', $row['next_change']) . 'Z' : null,
        'avatar' => $photo, 'version' => $row['version'],
    ];
}

function updateProfile(PDO $db, int $id, array $input): array
{
    $name = registrationNickname($input['nickname'] ?? null);
    $country = $input['country_code'];
    if ($country !== null && (!is_string($country) || !in_array($country, explode(' ', COUNTRY_CODES), true))) {
        throw new ProfileError('invalid_country', 422);
    }
    $replace = array_key_exists('avatar', $input);
    try {
        $new = saveAvatar($input['avatar'] ?? null);
    } catch (\InvalidArgumentException) {
        throw new ProfileError('invalid_avatar', 422);
    }
    try {
        $db->beginTransaction();
        $row = readProfile($db, $id, true);
        if ($row['version'] !== $input['version']) {
            throw new ProfileError('profile_changed', 409);
        }
        $rename = $name !== $row['nickname'];
        if ($rename && $row['next_change'] !== null) {
            throw new ProfileError('nickname_locked', 409);
        }
        $old = $row['avatar_key'];
        $stmt = $db->prepare('UPDATE account_profiles SET nickname=?,
            nickname_changed_at=IF(?,UTC_TIMESTAMP(6),nickname_changed_at),
            country_code=?,avatar_key=? WHERE account_id=?');
        try {
            $stmt->execute([$name, (int) $rename, $country, $replace ? $new : $old, $id]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new ProfileError('nickname_taken', 409);
            }
            throw $error;
        }
        $db->prepare('UPDATE accounts SET updated_at=UTC_TIMESTAMP(6) WHERE id=?')->execute([$id]);
        $result = profileResponseData(readProfile($db, $id, true));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($new !== null) {
            @unlink(avatarPath($new));
        }
        throw $error;
    }
    if ($replace && $old !== null) {
        @unlink(avatarPath($old));
    }
    return $result;
}

function changeProfilePassword(PDO $db, int $id, #[\SensitiveParameter] array $input): array
{
    $current = $input['current_password'];
    if (!is_string($current) || !preg_match('/\A[^\x00]{1,128}\z/u', $current)) {
        throw new ProfileError('invalid_fields', 422);
    }
    $issue = passwordIssue($input['password'], $input['password_confirmation']);
    if ($issue !== null) {
        throw new ProfileError($issue, 422);
    }
    $stmt = $db->prepare('SELECT password_hash FROM accounts WHERE id=?');
    $stmt->execute([$id]);
    $hash = $stmt->fetchColumn();
    if (!$hash || !password_verify($current, $hash)) {
        throw new ProfileError('wrong_password', 403);
    }
    if ($current === $input['password']) {
        throw new ProfileError('unchanged_password', 422);
    }
    $new = hashAccountPassword($input['password']);
    $db->beginTransaction();
    try {
        readProfile($db, $id, true);
        $stmt = $db->prepare('UPDATE accounts SET password_hash=?,updated_at=UTC_TIMESTAMP(6)
            WHERE id=? AND password_hash=?');
        $stmt->execute([$new, $id, $hash]);
        if ($stmt->rowCount() !== 1) {
            throw new ProfileError('session_expired', 401);
        }
        $db->prepare('UPDATE password_reset_tokens SET revoked_at=UTC_TIMESTAMP(6)
            WHERE account_id=? AND open_slot=1')->execute([$id]);
        $db->prepare('UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6)
            WHERE account_id=? AND revoked_at IS NULL')->execute([$id]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    sendSessionCookie(null);
    return ['status' => 'changed'];
}
