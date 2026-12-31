<?php

declare(strict_types=1);

use DartsMaster\Api\RegistrationError;
use function DartsMaster\Api\connectApiDatabase;
use DartsMaster\Api\ProfileError;
use function DartsMaster\Api\{sessionAccount, readProfile, profileResponseData, updateProfile, changeProfilePassword};
use function DartsMaster\Api\retryAfter;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function profileResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    profileResponse(405, ['error' => 'method_not_allowed']);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr') {
    profileResponse(403, ['error' => 'invalid_origin']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    profileResponse(415, ['error' => 'json_required']);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    profileResponse(422, ['error' => 'invalid_fields']);
}

try {
    $private = dirname(__DIR__, 2) . '/darts-private/api';
    require_once $private . '/RateLimit.php';
    require_once $private . '/Profile.php';

    $max = 3 * 1024 * 1024;
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || strlen($raw) > $max) {
        profileResponse(413, ['error' => 'body_too_large']);
    }
    try {
        $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        profileResponse(400, ['error' => 'invalid_json']);
    }
    if (!is_array($input)) {
        profileResponse(422, ['error' => 'invalid_fields']);
    }
    $action = $input['action'] ?? null;
    $fields = match ($action) {
        'read' => ['action'],
        'update' => ['action', 'version', 'nickname', 'country_code'],
        'password' => ['action', 'current_password', 'password', 'password_confirmation'],
        default => throw new ProfileError('invalid_fields', 422),
    };
    $allowed = $action === 'update' ? [...$fields, 'avatar'] : $fields;
    if (array_diff($fields, array_keys($input)) || array_diff(array_keys($input), $allowed)) {
        profileResponse(422, ['error' => 'invalid_fields']);
    }
    $db = connectApiDatabase();
    $user = sessionAccount($db);
    if (!$user) {
        profileResponse(401, ['error' => 'session_expired']);
    }
    $id = (int) $user['id'];
    if ($action !== 'read') {
        $wait = retryAfter('profile-' . $action, (string) $id, $action === 'password' ? 8 : 30);
        if ($wait > 0) {
            header("Retry-After: $wait");
            profileResponse(429, ['error' => 'rate_limited']);
        }
    }
    profileResponse(200, match ($action) {
        'read' => profileResponseData(readProfile($db, $id)),
        'update' => updateProfile($db, $id, $input),
        'password' => changeProfilePassword($db, $id, $input),
    });
} catch (ProfileError|RegistrationError $error) {
    profileResponse($error->getCode(), ['error' => $error->getMessage()]);
} catch (Throwable) {
    profileResponse(503, ['error' => 'service_unavailable']);
}
