<?php

declare(strict_types=1);

use DartsMaster\Api\PasswordResetError;
use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\passwordReset;
use function DartsMaster\Api\requestPasswordReset;
use function DartsMaster\Api\retryAfter;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function resetResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

// Répondre avant la recherche du compte et l'envoi SMTP. Un traitement en
// échec après l'accusé de réception ne doit jamais modifier la réponse.
function acceptResetRequest(PDO $db, string $email): never
{
    ignore_user_abort(true);
    $response = '{"status":"received"}';
    http_response_code(202);
    header('Content-Length: ' . strlen($response));
    echo $response;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
    try {
        requestPasswordReset($db, $email);
    } catch (Throwable) {
        error_log('Darts Master : échec du traitement de récupération.');
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    resetResponse(405, ['error' => 'method_not_allowed']);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr') {
    resetResponse(403, ['error' => 'invalid_origin']);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    resetResponse(422, ['error' => 'invalid_fields']);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    resetResponse(415, ['error' => 'json_required']);
}

try {
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) {
        resetResponse(413, ['error' => 'body_too_large']);
    }
    try {
        $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        resetResponse(400, ['error' => 'invalid_json']);
    }
    if (!is_array($input)) {
        resetResponse(422, ['error' => 'invalid_fields']);
    }
    $private = dirname(__DIR__, 2) . '/darts-private/api';
    require_once $private . '/PasswordReset.php';
    require_once $private . '/RateLimit.php';

    if (($input['action'] ?? null) === 'request') {
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        if (count($input) !== 2 || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            resetResponse(422, ['error' => 'invalid_fields']);
        }
        $wait = retryAfter('reset-ip', $_SERVER['REMOTE_ADDR'], 10)
            ?: retryAfter('reset-email', strtolower($email), 3);
        if (!$wait) {
            acceptResetRequest(connectApiDatabase(), $email);
        }
    } else {
        $wait = retryAfter('reset-validation', $_SERVER['REMOTE_ADDR'], 30);
    }
    if ($wait > 0) {
        header("Retry-After: $wait");
        resetResponse(429, ['error' => 'rate_limited']);
    }
    resetResponse(200, passwordReset(connectApiDatabase(), $input));
} catch (PasswordResetError $error) {
    resetResponse($error->getCode(), ['error' => $error->getMessage()]);
} catch (Throwable) {
    resetResponse(503, ['error' => 'service_unavailable']);
}
