<?php

declare(strict_types=1);

use function DartsMaster\Api\connectDatabase;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/api/Database.php';

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "L’extension pdo_mysql est absente.\n");
    exit(1);
}

try {
    $db = connectDatabase();
} catch (PDOException $error) {
    $sqlState = $error->errorInfo[0] ?? 'inconnu';
    fwrite(STDERR, "Connexion MySQL échouée (SQLSTATE $sqlState).\n");
    exit(1);
} catch (RuntimeException | JsonException) {
    fwrite(STDERR, "Vérifie DARTS_DB_CONFIG et le contenu du fichier JSON externe.\n");
    exit(1);
}

try {
    $statement = $db->prepare('SELECT CAST(? AS UNSIGNED)');
    $statement->execute(['1']);
    if ((int) $statement->fetchColumn() !== 1) {
        throw new RuntimeException('Résultat SQL inattendu.');
    }
} catch (PDOException | RuntimeException) {
    fwrite(STDERR, "La requête de vérification a échoué.\n");
    exit(1);
}

printf(
    "PHP %s / MySQL %s / pdo_mysql : connexion et requête préparée OK.\n",
    PHP_VERSION,
    $db->getAttribute(PDO::ATTR_SERVER_VERSION),
);
