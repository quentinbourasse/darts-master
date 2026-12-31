<?php

declare(strict_types=1);

use function DartsMaster\Api\connectApiDatabase;
use function DartsMaster\Api\guestTrial;

// Gabarit hors de www. Seule la copie temporaire reçoit une empreinte et une échéance.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');
$token = $_SERVER['HTTP_X_DARTS_DIAGNOSTIC'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || time() >= (int) '__EXPIRES__'
    || strlen($token) !== 64
    || !hash_equals('__TOKEN_HASH__', hash('sha256', $token))) {
    http_response_code(404);
    exit;
}

function diagnoseMysql(): string
{
    $private = dirname(__DIR__, 2) . '/darts-private';
    if (!extension_loaded('pdo_mysql')) {
        return 'pdo_missing';
    }
    if (!is_readable($private . '/api/Database.php')) {
        return 'module_unreadable';
    }
    require_once $private . '/api/Database.php';
    $override = getenv('DARTS_DB_CONFIG');
    $path = $override === false ? $private . '/database.json' : $override;
    if (!$path || !is_file($path) || !is_readable($path) || ($raw = file_get_contents($path)) === false) {
        return $override === false ? 'config_unreadable' : 'override_unreadable';
    }
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        return 'config_bom';
    }
    try {
        $config = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return 'invalid_json';
    }
    foreach (['host', 'database', 'user', 'password'] as $key) {
        if (!is_string($config[$key] ?? null) || $config[$key] === '') {
            return 'invalid_' . $key;
        }
    }
    $port = $config['port'] ?? 3306;
    if (!is_int($port) || $port < 1 || $port > 65535) {
        return 'invalid_port';
    }

    $stage = 'connection';
    try {
        $db = connectApiDatabase();
        $stage = 'select';
        if ((int) $db->query('SELECT 1')->fetchColumn() !== 1) {
            return $stage;
        }
        $stage = 'tables';
        foreach (['schema_migrations', 'accounts', 'account_profiles', 'account_sessions',
                  'invitation_requests', 'invitations', 'password_reset_tokens', 'guest_trials'] as $table) {
            $db->query("SELECT 1 FROM $table LIMIT 0");
        }
        $stage = 'migrations';
        $sql = "SELECT COUNT(*) FROM schema_migrations WHERE version IN ('0001','0002','0003')";
        if ((int) $db->query($sql)->fetchColumn() !== 3) {
            return $stage;
        }
        $db->query('SELECT first_name, message FROM invitation_requests LIMIT 0');
        $stage = 'guest_module';
        require_once $private . '/api/GuestTrial.php';
        $_COOKIE = [];
        $stage = 'guest_read';
        if (guestTrial($db, null) !== [200, ['status' => 'uninitialized']]) {
            return $stage;
        }
        $stage = 'admin_module';
        require_once $private . '/api/Invitations.php';
        return 'ok';
    } catch (PDOException $error) {
        return match ((int) ($error->errorInfo[1] ?? $error->getCode())) {
            1045 => 'auth_denied',
            1044, 1142, 1143 => 'permission_denied',
            1049 => 'unknown_database',
            1040, 1203, 1226 => 'quota',
            2002, 2003, 2005 => 'unreachable',
            2026 => 'tls',
            1146 => 'missing_table',
            1054 => 'missing_column',
            default => $stage,
        };
    } catch (Throwable) {
        return $stage;
    }
}

try {
    echo diagnoseMysql();
} catch (Throwable) {
    echo 'initialization';
}
