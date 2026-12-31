<?php

declare(strict_types=1);

use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\guestTrial;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function trialResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    trialResponse(405, ['error'=>'method_not_allowed']);
}
if (($_SERVER['QUERY_STRING'] ?? '') !== '') {
    trialResponse(422, ['error'=>'invalid_fields']);
}

try {
    $input = null;
    if ($method === 'POST') {
        if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr') {
            trialResponse(403, ['error'=>'invalid_origin']);
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
            trialResponse(415, ['error'=>'json_required']);
        }
        $raw = file_get_contents('php://input', false, null, 0, 1025);
        if ($raw === false || strlen($raw) > 1024) {
            trialResponse(413, ['error'=>'body_too_large']);
        }
        try {
            $input = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            trialResponse(400, ['error'=>'invalid_json']);
        }
        if (!is_array($input)) {
            trialResponse(422, ['error'=>'invalid_fields']);
        }
    }
    require_once dirname(__DIR__, 2) . '/darts-private/api/GuestTrial.php';
    [$code, $response] = guestTrial(connectApiDatabase(), $input);
    trialResponse($code, $response);
} catch (Throwable) {
    trialResponse(503, ['error'=>'service_unavailable']);
}
