<?php

declare(strict_types=1);

use function DartsMaster\Api\currentUser;

// Point d'entrée pour www/api/session.php. Les modules PHP restent hors de www.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo '{"error":"method_not_allowed"}';
    exit;
}

try {
    require_once dirname(__DIR__, 2) . '/darts-private/api/Session.php';
    $user = currentUser();
    echo json_encode(['authenticated' => $user !== null, 'user' => $user], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo '{"error":"service_unavailable"}';
}
