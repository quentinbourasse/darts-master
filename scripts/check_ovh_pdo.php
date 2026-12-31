<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

// Ce fichier se teste depuis la racine web, au même niveau que index.html.
ini_set('display_errors', '0');
header('Cache-Control: no-store');

$privateDirectory = dirname(__DIR__) . '/darts-private';
$tokenContents = @file_get_contents($privateDirectory . '/pdo-check.token');
$expectedToken = $tokenContents === false ? '' : trim($tokenContents);
$providedToken = $_SERVER['HTTP_X_DARTS_PROBE_TOKEN'] ?? '';

if (
    ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || strlen($expectedToken) < 32
    || !hash_equals($expectedToken, $providedToken)
) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$configPath = $privateDirectory . '/database.json';
$configReadable = is_file($configPath) && is_readable($configPath);
$result = [
    'pdo_mysql' => extension_loaded('pdo_mysql'),
    'config_readable' => $configReadable,
    'select_1' => false,
];

if ($result['pdo_mysql'] && $configReadable) {
    try {
        require $privateDirectory . '/Database.php';
        if (putenv('DARTS_DB_CONFIG=' . $configPath)) {
            $db = connectDatabase();
            $result['select_1'] = (string) $db->query('SELECT 1')->fetchColumn() === '1';
        }
    } catch (Throwable) {
        // La réponse HTTP contient uniquement le résultat des contrôles.
    }
}

http_response_code($result['select_1'] ? 200 : 503);
echo json_encode($result, JSON_THROW_ON_ERROR);
