<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use InvalidArgumentException;
use Normalizer;
use PDO;
use PDOException;
use Throwable;

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Avatar.php';
require_once __DIR__ . '/Password.php';

final class RegistrationError extends \RuntimeException
{
}

// ISO 3166-1 alpha-2, sans codes de régions ou territoires fictifs.
const COUNTRY_CODES =
    'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS ' .
    'BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE ' .
    'EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM ' .
    'HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC ' .
    'LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA ' .
    'NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW ' .
    'SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO ' .
    'TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';

function registrationNickname(mixed $value): string
{
    if (!is_string($value) || strlen($value) > 512) {
        throw new RegistrationError('invalid_nickname', 422);
    }
    $nickname = Normalizer::normalize(preg_replace('/\A\s+|\s+\z/u', '', $value), Normalizer::FORM_C);
    if ($nickname === false || !preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{3,20}\z/u', $nickname)
        || !preg_match('/[\p{L}\p{N}\p{S}\p{P}]/u', $nickname)) {
        throw new RegistrationError('invalid_nickname', 422);
    }
    return $nickname;
}

function readInvitation(PDO $db, string $hash, bool $lock = false): array
{
    $sql = <<<'SQL'
        SELECT id,kind,email,expires_at FROM invitations i
        WHERE token_hash=? AND open_slot=1 AND sent_at<=UTC_TIMESTAMP(6) AND expires_at>UTC_TIMESTAMP(6)
          AND (kind='bootstrap_admin' OR (
              EXISTS (SELECT 1 FROM accounts WHERE id=i.invited_by AND role='admin' AND status='active')
              AND (request_id IS NULL OR EXISTS (
                  SELECT 1 FROM invitation_requests WHERE id=i.request_id AND status='accepted'
              ))
          ))
        SQL;
    $stmt = $db->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    if (!$row || ($row['kind'] === 'bootstrap_admin'
        && $db->query("SELECT 1 FROM accounts WHERE role='admin' LIMIT 1")->fetchColumn())) {
        throw new RegistrationError('invalid_invitation', 410);
    }
    return $row;
}

function registration(PDO $db, #[\SensitiveParameter] array $input): array
{
    $action = $input['action'] ?? null;
    $fields = match ($action) {
        'inspect' => [],
        'nickname' => ['nickname'],
        'register' => ['nickname', 'password', 'password_confirmation', 'country_code', 'avatar'],
        default => throw new RegistrationError('invalid_fields', 422),
    };
    if (array_diff(array_keys($input), ['action', 'token', ...$fields])) {
        throw new RegistrationError('invalid_fields', 422);
    }
    $token = $input['token'] ?? null;
    if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        throw new RegistrationError('invalid_invitation', 410);
    }
    $hash = hash('sha256', $token, true);
    $invite = readInvitation($db, $hash);
    if ($action === 'inspect') {
        return ['email' => $invite['email'], 'expires_at' => str_replace(' ', 'T', $invite['expires_at']) . 'Z'];
    }

    $nickname = registrationNickname($input['nickname'] ?? null);
    if ($action === 'nickname') {
        $stmt = $db->prepare('SELECT 1 FROM account_profiles WHERE nickname_key=LOWER(?)');
        $stmt->execute([$nickname]);
        return ['available' => !$stmt->fetchColumn()];
    }
    if (sessionAccount($db) !== null) {
        throw new RegistrationError('already_authenticated', 409);
    }
    $password = $input['password'] ?? null;
    $issue = passwordIssue($password, $input['password_confirmation'] ?? null);
    if ($issue !== null) {
        throw new RegistrationError($issue, 422);
    }
    $country = $input['country_code'] ?? null;
    if ($country !== null && (!is_string($country) || !in_array($country, explode(' ', COUNTRY_CODES), true))) {
        throw new RegistrationError('invalid_country', 422);
    }

    // Préparer les opérations coûteuses hors transaction, après contrôle du lien.
    $passwordHash = hashAccountPassword($password);
    try {
        $avatar = saveAvatar($input['avatar'] ?? null);
    } catch (InvalidArgumentException) {
        throw new RegistrationError('invalid_avatar', 422);
    }

    try {
        $db->beginTransaction();
        $invite = readInvitation($db, $hash, true);
        $role = $invite['kind'] === 'bootstrap_admin' ? 'admin' : 'player';
        $stmt = $db->prepare('INSERT INTO accounts (email,password_hash,role,email_verified_at,last_login_at)
            VALUES (?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))');
        try {
            $stmt->execute([$invite['email'], $passwordHash, $role]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new RegistrationError('invalid_invitation', 410);
            }
            throw $e;
        }
        $accountId = (int) $db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO account_profiles (account_id,nickname,country_code,avatar_key)
            VALUES (?,?,?,?)');
        try {
            $stmt->execute([$accountId, $nickname, $country, $avatar]);
        } catch (PDOException $e) {
            // Le contrôle de disponibilité ne réserve pas le pseudo. MySQL tranche les courses.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new RegistrationError('nickname_taken', 409);
            }
            throw $e;
        }
        $stmt = $db->prepare('UPDATE invitations SET accepted_by=?, used_at=UTC_TIMESTAMP(6)
            WHERE id=? AND open_slot=1 AND expires_at>UTC_TIMESTAMP(6)');
        $stmt->execute([$accountId, $invite['id']]);
        if ($stmt->rowCount() !== 1) {
            throw new RegistrationError('invalid_invitation', 410);
        }
        $session = createSession($db, $accountId);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($avatar !== null) {
            @unlink(dirname(__DIR__) . '/avatars/' . $avatar);
        }
        throw $e;
    }
    sendSessionCookie($session);
    return ['authenticated' => true, 'user' => ['nickname' => $nickname, 'role' => $role]];
}
