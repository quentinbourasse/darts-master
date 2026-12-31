<?php

declare(strict_types=1);

use DartsMaster\Api\RegistrationError;
use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\registration;
use function DartsMaster\Api\retryAfter;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function registrationResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    registrationResponse(405, ['error' => 'method_not_allowed']);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr') {
    registrationResponse(403, ['error' => 'invalid_origin']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    registrationResponse(415, ['error' => 'json_required']);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    registrationResponse(422, ['error' => 'invalid_fields']);
}

try {
    $private = dirname(__DIR__, 2) . '/darts-private/api';
    require_once $private . '/RateLimit.php';
    require_once $private . '/Registration.php';

    $wait = retryAfter('registration', $_SERVER['REMOTE_ADDR'], 90);
    if ($wait > 0) {
        header("Retry-After: $wait");
        registrationResponse(429, ['error' => 'rate_limited']);
    }
    $max = 3 * 1024 * 1024;
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || strlen($raw) > $max) {
        registrationResponse(413, ['error' => 'body_too_large']);
    }
    try {
        $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        registrationResponse(400, ['error' => 'invalid_json']);
    }
    if (!is_array($input)) {
        registrationResponse(422, ['error' => 'invalid_fields']);
    }
    $result = registration(connectApiDatabase(), $input);
    registrationResponse($input['action'] === 'register' ? 201 : 200, $result);
} catch (RegistrationError $error) {
    registrationResponse($error->getCode(), ['error' => $error->getMessage()]);
} catch (Throwable) {
    registrationResponse(503, ['error' => 'service_unavailable']);
}
