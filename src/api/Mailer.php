<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

function accountMailer(string $email): PHPMailer
{
    $private = dirname(__DIR__);
    $raw = file_get_contents($private . '/smtp.json');
    if ($raw === false) {
        throw new RuntimeException('Configuration SMTP indisponible.');
    }
    $config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 16, JSON_THROW_ON_ERROR);
    $sender = 'noreply@darts-master.fr';
    if (($config['host'] ?? null) !== 'smtp.mail.ovh.net'
        || ($config['port'] ?? null) !== 465 || ($config['encryption'] ?? null) !== 'ssl'
        || ($config['username'] ?? null) !== $sender || ($config['from_email'] ?? null) !== $sender
        || !is_string($config['password'] ?? null) || $config['password'] === ''
        || !is_string($config['from_name'] ?? null) || trim($config['from_name']) === '') {
        throw new RuntimeException('Configuration SMTP incorrecte.');
    }

    require_once $private . '/PHPMailer/Exception.php';
    require_once $private . '/PHPMailer/PHPMailer.php';
    require_once $private . '/PHPMailer/SMTP.php';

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
    $mail->Encoding = PHPMailer::ENCODING_BASE64;
    $mail->setFrom($sender, $config['from_name']);
    $mail->addAddress($email);
    $mail->addEmbeddedImage(__DIR__ . '/mail/banner.png', 'darts-banner', 'darts-master.png');
    $mail->isHTML(true);
    return $mail;
}
