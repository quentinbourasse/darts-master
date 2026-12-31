<?php

declare(strict_types=1);

use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\login;
use function DartsMaster\Api\logout;
use function DartsMaster\Api\retryAfter;
use function DartsMaster\Api\sessionAccount;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function authResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    authResponse(405, ['error' => 'method_not_allowed']);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr') {
    authResponse(403, ['error' => 'invalid_origin']);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    authResponse(422, ['error' => 'invalid_fields']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    authResponse(415, ['error' => 'json_required']);
}

try {
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) {
        authResponse(413, ['error' => 'body_too_large']);
    }
    try {
        $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        authResponse(400, ['error' => 'invalid_json']);
    }
    $private = dirname(__DIR__, 2) . '/darts-private/api';
    require_once $private . '/Authentication.php';
    require_once $private . '/RateLimit.php';

    if ($input === ['action' => 'logout']) {
        logout();
        authResponse(200, ['authenticated' => false, 'user' => null]);
    }
    if (!is_array($input) || count($input) !== 3 || ($input['action'] ?? null) !== 'login'
        || !is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)) {
        authResponse(422, ['error' => 'invalid_fields']);
    }
    $email = trim($input['email']);
    $password = $input['password'];
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/\A[^\x00]{1,128}\z/u', $password)) {
        authResponse(422, ['error' => 'invalid_fields']);
    }

    // Vérifier le réseau en premier. Les requêtes déjà limitées ne doivent
    // pas consommer le quota de nouvelles adresses e-mail.
    $wait = retryAfter('login-ip', $_SERVER['REMOTE_ADDR'], 30);
    if (!$wait) {
        $wait = retryAfter('login-email', strtolower($email), 10);
    }
    if ($wait > 0) {
        header("Retry-After: $wait");
        authResponse(429, ['error' => 'rate_limited']);
    }

    $db = connectApiDatabase();
    if (sessionAccount($db) !== null) {
        authResponse(409, ['error' => 'already_authenticated']);
    }
    $user = login($db, $email, $password);
    if ($user === null) {
        authResponse(401, ['error' => 'invalid_credentials']);
    }
    authResponse(200, ['authenticated' => true, 'user' => $user]);
} catch (Throwable) {
    authResponse(503, ['error' => 'service_unavailable']);
}
