<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PDO;
use PDOException;

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/RateLimit.php';

const GUEST_COOKIE = '__Host-darts_guest';
const DEMO_501 = [
    'mode' => '501',
    'entries' => ['keypad', 'board'],
    'voice' => true,
    'bot' => true,
    'camera' => false,
    'full_statistics' => false,
    'online' => false,
];
const TRIAL_FINISHED = ['status'=>'finished', 'next_actions'=>['login', 'request_invitation']];

function guestHash(): ?string
{
    $token = $_COOKIE[GUEST_COOKIE] ?? null;
    return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token)
        ? hash('sha256', $token, true) : null;
}

function prepareGuest(): void
{
    setcookie(GUEST_COOKIE, bin2hex(random_bytes(32)), [
        'expires' => time() + 365 * 86400,
        'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/** L'identifiant de partie seul ne permet jamais de consulter ou modifier une démo. */
function readTrial(PDO $db, string $hash): array
{
    $stmt = $db->prepare('SELECT game_id,finished_at FROM guest_trials WHERE browser_token_hash=?');
    $stmt->execute([$hash]);
    $trial = $stmt->fetch();
    if (!$trial) {
        return ['status'=>'available'] + DEMO_501;
    }
    if ($trial['finished_at'] !== null) {
        return TRIAL_FINISHED;
    }
    return ['status'=>'active', 'game_id'=>$trial['game_id']] + DEMO_501;
}

/** @return array{int, array} Code HTTP et réponse publique. */
function guestTrial(PDO $db, ?array $input): array
{
    $hash = guestHash();
    if (sessionAccount($db) !== null) {
        return $input === null ? [200, ['status'=>'authenticated']] : [409, ['error'=>'already_authenticated']];
    }
    if ($input === null) {
        return [200, $hash === null ? ['status'=>'uninitialized'] : readTrial($db, $hash)];
    }

    // Le navigateur doit renvoyer le cookie avant de réserver une partie.
    // Ne jamais consommer une démo sur une simple visite ou si les cookies sont bloqués.
    if ($input === ['action'=>'prepare']) {
        if ($hash === null) {
            prepareGuest();
            return [200, ['status'=>'available'] + DEMO_501];
        }
        return [200, readTrial($db, $hash)];
    }
    $action = $input['action'] ?? null;
    $game = $input['game_id'] ?? null;
    if (!in_array($action, ['start','resume','finish','abandon'], true) || count($input) !== 3
        || !array_key_exists('mode', $input) || !is_string($game) || !preg_match('/\A[0-9a-f]{32}\z/', $game)) {
        return [422, ['error'=>'invalid_fields']];
    }
    if ($input['mode'] !== '501') {
        return [422, ['error'=>'invalid_mode']];
    }
    if ($hash === null) {
        return [409, ['error'=>'guest_cookie_required']];
    }

    if ($action === 'finish' || $action === 'abandon') {
        // Même état final et même date en cas de répétition après une réponse perdue.
        $stmt = $db->prepare('UPDATE guest_trials SET finished_at=UTC_TIMESTAMP(6)
            WHERE browser_token_hash=? AND game_id=? AND finished_at IS NULL');
        $stmt->execute([$hash, $game]);
        if ($stmt->rowCount() === 0) {
            $stmt = $db->prepare('SELECT 1 FROM guest_trials
                WHERE browser_token_hash=? AND game_id=? AND finished_at IS NOT NULL');
            $stmt->execute([$hash, $game]);
            if (!$stmt->fetchColumn()) {
                return [409, ['error'=>'trial_mismatch']];
            }
        }
        return [200, TRIAL_FINISHED];
    }

    $state = readTrial($db, $hash);
    if ($action === 'start' && $state['status'] === 'available') {
        // Limiter les créations en masse, sans restreindre les reprises ou la clôture.
        $wait = retryAfter('guest-start', $_SERVER['REMOTE_ADDR'], 30);
        if ($wait > 0) {
            header("Retry-After: $wait");
            return [429, ['error'=>'rate_limited']];
        }
        $stmt = $db->prepare('INSERT INTO guest_trials (browser_token_hash,game_id) VALUES (?,?)');
        try {
            $stmt->execute([$hash, $game]);
            return [201, ['status'=>'active', 'game_id'=>$game] + DEMO_501];
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            // Les deux index uniques tranchent aussi entre deux onglets concurrents.
            $state = readTrial($db, $hash);
            if ($state['status'] === 'available') {
                return [409, ['error'=>'game_unavailable']];
            }
        }
    }

    if ($state['status'] === 'finished') {
        return [410, ['error'=>'trial_finished'] + TRIAL_FINISHED];
    }
    if (($state['game_id'] ?? null) !== $game) {
        return [409, ['error'=>$action === 'start' ? 'trial_in_progress' : 'trial_mismatch']];
    }
    return [200, $state];
}
