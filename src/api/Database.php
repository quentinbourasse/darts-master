<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use RuntimeException;

// Sur OVH, les modules sont dans darts-private/api, à côté de database.json.
function connectApiDatabase(): PDO
{
    $configPath = getenv('DARTS_DB_CONFIG');
    return connectDatabase($configPath === false ? dirname(__DIR__) . '/database.json' : $configPath);
}

function connectDatabase(?string $configPath = null): PDO
{
    $configPath ??= getenv('DARTS_DB_CONFIG');
    if ($configPath === false || $configPath === '' || !is_readable($configPath)) {
        throw new RuntimeException('Configuration MySQL externe introuvable ou illisible.');
    }

    $json = file_get_contents($configPath);
    if ($json === false) {
        throw new RuntimeException('Impossible de lire la configuration MySQL externe.');
    }

    $config = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    foreach (['host', 'database', 'user', 'password'] as $key) {
        if (!is_string($config[$key] ?? null) || $config[$key] === '') {
            throw new RuntimeException("Paramètre MySQL manquant ou invalide : $key.");
        }
    }

    $port = $config['port'] ?? 3306;
    if (!is_int($port) || $port < 1 || $port > 65535) {
        throw new RuntimeException('Port MySQL invalide.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $config['host'],
        $port,
        $config['database'],
    );

    return new PDO($dsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
