<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use RuntimeException;

// Fenêtre fixe de dix minutes, partagée entre les processus PHP de la bêta.
// Le fichier privé est renouvelé au premier appel de la fenêtre suivante.
function retryAfter(string $scope, string $identifier, int $limit): int
{
    $file = fopen(dirname(__DIR__) . '/' . $scope . '.rate', 'c+');
    if ($file === false) {
        throw new RuntimeException('Compteur indisponible.');
    }
    try {
        if (!flock($file, LOCK_EX)) {
            throw new RuntimeException('Compteur verrouillé.');
        }
        $now = time();
        $raw = stream_get_contents($file);
        $state = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (($state['until'] ?? 0) <= $now) {
            $state = ['until' => $now + 600, 'salt' => bin2hex(random_bytes(16)), 'hits' => []];
        }
        $key = hash_hmac('sha256', $identifier, $state['salt']);
        $count = $state['hits'][$key] ?? 0;
        if ($count >= $limit || ($count === 0 && count($state['hits']) >= 1000)) {
            return $state['until'] - $now;
        }
        $state['hits'][$key] = $count + 1;
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
            throw new RuntimeException('Écriture du compteur impossible.');
        }
        return 0;
    } finally {
        fclose($file);
    }
}
