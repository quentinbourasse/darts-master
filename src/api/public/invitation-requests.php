<?php

declare(strict_types=1);

use function DartsMaster\Api\invitationFields;
use function DartsMaster\Api\invitationRetryAfter;
use function DartsMaster\Api\requestInvitation;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function requestError(int $status, string $code): never
{
    http_response_code($status);
    echo json_encode(['error' => $code]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    requestError(405, 'method_not_allowed');
}
$type = explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0];
if (strtolower(trim($type)) !== 'application/json') {
    requestError(415, 'json_required');
}

try {
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        requestError(413, 'body_too_large');
    }
    try {
        $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        requestError(400, 'invalid_json');
    }

    require_once dirname(__DIR__, 2) . '/darts-private/api/InvitationRequests.php';
    $fields = invitationFields($body);
    if ($fields === null) {
        requestError(422, 'invalid_fields');
    }
    $retry = invitationRetryAfter($_SERVER['REMOTE_ADDR']);
    if ($retry > 0) {
        header('Retry-After: ' . $retry);
        requestError(429, 'rate_limited');
    }
    requestInvitation($fields);
    http_response_code(202);
    echo '{"status":"received"}';
} catch (Throwable) {
    requestError(503, 'service_unavailable');
}
