<?php

declare(strict_types=1);

use DartsMaster\Api\InvitationError;
use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\invitationList;
use function DartsMaster\Api\manageInvitation;
use function DartsMaster\Api\sessionAccount;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function adminResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    adminResponse(405, ['error' => 'method_not_allowed']);
}

try {
    $private = dirname(__DIR__, 2) . '/darts-private/api';
    require_once $private . '/Session.php';
    require_once $private . '/Invitations.php';
    $db = connectApiDatabase();
    $account = sessionAccount($db);
    if ($account === null) {
        adminResponse(401, ['error' => 'authentication_required']);
    }
    if ($account['role'] !== 'admin') {
        adminResponse(403, ['error' => 'admin_required']);
    }

    if ($method === 'GET') {
        $view = $_GET['view'] ?? 'requests';
        $before = isset($_GET['before'])
            ? filter_var($_GET['before'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;
        if (!is_string($view) || $before === false || array_diff(array_keys($_GET), ['view', 'before'])) {
            adminResponse(422, ['error' => 'invalid_fields']);
        }
        adminResponse(200, invitationList($db, $view, $before));
    }

    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://darts-master.fr'
        || ($_SERVER['HTTP_X_DARTS_ADMIN'] ?? '') !== '1') {
        adminResponse(403, ['error' => 'invalid_origin']);
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
        adminResponse(415, ['error' => 'json_required']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 2049);
    if ($raw === false || strlen($raw) > 2048) {
        adminResponse(413, ['error' => 'body_too_large']);
    }
    try {
        $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        adminResponse(400, ['error' => 'invalid_json']);
    }
    if (!is_array($input) || $_GET) {
        adminResponse(422, ['error' => 'invalid_fields']);
    }
    $result = manageInvitation($db, (int) $account['id'], $input);
    adminResponse($result['status'] === 'unsent' ? 502 : 200, $result);
} catch (InvitationError $error) {
    adminResponse($error->getCode(), ['error' => $error->getMessage()]);
} catch (Throwable) {
    adminResponse(503, ['error' => 'service_unavailable']);
}
