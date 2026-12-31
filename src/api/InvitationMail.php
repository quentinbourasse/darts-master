<?php

declare(strict_types=1);

namespace DartsMaster\Api;

use RuntimeException;

require_once __DIR__ . '/Mailer.php';

function sendInvitationMail(string $email, string $token): void
{
    $mail = accountMailer($email);
    $mail->Subject = 'Votre invitation à la bêta privée de Darts Master 🎯';

    // Domaine fixe, jeton dans le fragment pour la future page d'inscription.
    $link = 'https://darts-master.fr/#inscription/' . $token;
    $template = file_get_contents(__DIR__ . '/mail/invitation.html');
    if ($template === false || !str_contains($template, '{{link}}')) {
        throw new RuntimeException('Modèle d’invitation incomplet.');
    }
    $mail->Body = str_replace('{{link}}', htmlspecialchars($link, ENT_QUOTES, 'UTF-8'), $template);
    $mail->AltBody = "Darts Master · Bêta privée\n\nVotre place est réservée.\n\n"
        . "Créez votre compte avec ce lien personnel, valable 7 jours et utilisable une seule fois.\n"
        . "$link\n\nSi cette invitation ne vous est pas destinée, vous pouvez ignorer ce message.";
    $mail->send();
}
