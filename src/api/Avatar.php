<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Valide et réencode la photo. Ni le fichier source ni ses métadonnées ne sont conservés. */
function saveAvatar(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value) || !preg_match('~\Adata:image/(jpeg|png);base64,~', $value, $match)) {
        throw new InvalidArgumentException('invalid_avatar');
    }

    $bytes = base64_decode(substr($value, strlen($match[0])), true);
    if ($bytes === false || $bytes === '' || strlen($bytes) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('invalid_avatar');
    }
    $size = @getimagesizefromstring($bytes);
    if (!$size || $size['mime'] !== 'image/' . $match[1]
        || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > 4096
        || $size[0] * $size[1] > 12000000) {
        throw new InvalidArgumentException('invalid_avatar');
    }
    $source = @imagecreatefromstring($bytes);
    if (!$source) {
        throw new InvalidArgumentException('invalid_avatar');
    }
    $side = min($size[0], $size[1]);
    $target = min(512, $side);
    $output = imagecreatetruecolor($target, $target);
    imagefill($output, 0, 0, imagecolorallocate($output, 25, 27, 32));
    if (!imagecopyresampled($output, $source, 0, 0, intdiv($size[0] - $side, 2),
        intdiv($size[1] - $side, 2), $target, $target, $side, $side)) {
        throw new RuntimeException('Redimensionnement impossible.');
    }

    $dir = dirname(__DIR__) . '/avatars';
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
        throw new RuntimeException('Dossier des photos indisponible.');
    }
    $key = bin2hex(random_bytes(16)) . '.jpg';
    $path = $dir . '/' . $key;
    $stream = fopen($path, 'xb');
    if ($stream === false) {
        throw new RuntimeException('Photo non enregistrée.');
    }
    try {
        try {
            if (!imagejpeg($output, $stream, 88) || !fflush($stream) || ftell($stream) < 1) {
                throw new RuntimeException('Écriture de la photo impossible.');
            }
        } finally {
            fclose($stream);
        }
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    }
    return $key;
}
