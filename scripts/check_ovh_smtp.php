<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

// Contrôle temporaire à déposer à côté de index.html, puis à retirer.
ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$private = dirname(__DIR__) . '/darts-private';
$dir = $private . '/smtp-test';
$ticket = $dir . '/ticket.sha256';
$token = $_POST['token'] ?? null;
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !is_string($token)
    || strlen($token) !== 64
    || !hash_equals((string) @file_get_contents($ticket), hash('sha256', $token))
) {
    http_response_code(404);
    exit;
}

$recipient = $_POST['recipient'] ?? null;
if (!is_string($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    exit("Vérifiez l’adresse de destination.");
}

$step = 'lecture de darts-private/smtp.json';
try {
    $raw = @file_get_contents($private . '/smtp.json');
    if ($raw === false) {
        throw new RuntimeException();
    }
    $step = 'format JSON de smtp.json';
    $config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 16, JSON_THROW_ON_ERROR);
    $step = 'paramètres SMTP OVH';
    $sender = 'noreply@darts-master.fr';
    if (
        ($config['host'] ?? null) !== 'smtp.mail.ovh.net'
        || ($config['port'] ?? null) !== 465
        || ($config['encryption'] ?? null) !== 'ssl'
        || ($config['username'] ?? null) !== $sender
        || ($config['from_email'] ?? null) !== $sender
        || !is_string($config['password'] ?? null) || $config['password'] === ''
        || !is_string($config['from_name'] ?? null) || trim($config['from_name']) === ''
    ) {
        throw new RuntimeException();
    }

    $step = 'chargement de PHPMailer et OpenSSL';
    if (!extension_loaded('openssl')) {
        throw new RuntimeException();
    }
    require $dir . '/Exception.php';
    require $dir . '/PHPMailer.php';
    require $dir . '/SMTP.php';

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $config['host'];
    $mail->Port = $config['port'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    $mail->SMTPAuth = true;
    $mail->Username = $sender;
    $mail->Password = $config['password'];
    $mail->Timeout = 12;
    $mail->Hostname = 'darts-master.fr';
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($sender, $config['from_name']);
    $mail->addAddress($recipient);
    $mail->Subject = 'Darts Master – Test SMTP';
    $mail->isHTML(true);
    $mail->Body = <<<'HTML'
    <!doctype html><html lang="fr"><body style="margin:0;background:#101114;color:#faf9f2">
    <div style="max-width:520px;margin:auto;padding:32px;background:#191b20;font:16px/1.5 Arial,sans-serif">
      <strong style="font-size:23px;color:#faf9f2">DARTS<span style="color:#deff42">MASTER</span></strong>
      <h1 style="font-size:28px;color:#deff42">Test SMTP</h1>
      <p>Ce message de test a été envoyé par le script PHP de Darts Master via le serveur SMTP d’OVHcloud.</p>
      <p style="color:#b7bac2">Aucun compte n’a été créé. Aucune action n’est nécessaire.</p>
    </div></body></html>
    HTML;
    $mail->AltBody = 'Test SMTP de Darts Master envoyé depuis PHP via OVHcloud. Aucune action nécessaire.';

    // Un seul POST peut consommer le ticket, même si deux requêtes arrivent ensemble.
    if (!@unlink($ticket)) {
        http_response_code(409);
        exit("Ticket déjà utilisé ou dossier privé non accessible en écriture.");
    }
    $step = 'connexion TLS ou authentification SMTP';
    if (!$mail->smtpConnect()) {
        throw new RuntimeException();
    }
    $step = 'envoi SMTP';
    $mail->send();
    echo "SMTP OK — message accepté par OVH. Vérifiez la réception et les indésirables.";
} catch (Throwable) {
    // Ne jamais retourner les exceptions, la configuration ou le dialogue SMTP.
    http_response_code(503);
    echo "Échec du test — étape : " . $step . ".";
}
