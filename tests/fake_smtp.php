<?php

declare(strict_types=1);

// Serveur de test minimal, dans la boucle locale du conteneur sans réseau.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
$ctx = stream_context_create(['ssl' => ['local_cert' => '/tmp/cert.pem', 'local_pk' => '/tmp/key.pem']]);
$server = stream_socket_server('tls://127.0.0.1:465', $errno, $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$server) {
    throw new RuntimeException($errstr);
}
touch('/tmp/smtp-ready');
while ($client = stream_socket_accept($server, 30)) {
    stream_set_timeout($client, 5);
    $authenticated = false;
    $recipient = null;
    fwrite($client, "220 test.local ESMTP\r\n");
    while ($line = fgets($client)) {
        $command = trim($line);
        if (str_starts_with($command, 'EHLO ')) {
            fwrite($client, "250-test.local\r\n250 AUTH LOGIN\r\n");
        } elseif ($command === 'AUTH LOGIN') {
            fwrite($client, "334 VXNlcm5hbWU6\r\n");
            $user = base64_decode(trim(fgets($client)));
            fwrite($client, "334 UGFzc3dvcmQ6\r\n");
            $password = base64_decode(trim(fgets($client)));
            $authenticated = $user === 'noreply@darts-master.fr' && $password === 'fiction';
            fwrite($client, $authenticated ? "235 OK\r\n" : "535 Refused\r\n");
        } elseif ($command === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        } elseif (!$authenticated) {
            fwrite($client, "530 Authentication required\r\n");
        } elseif (preg_match('/^RCPT TO:\s*<([^>]+)>/i', $command, $match)) {
            $recipient = $match[1];
            fwrite($client, "250 OK\r\n");
        } elseif ($command === 'DATA' && $recipient !== null) {
            fwrite($client, "354 Continue\r\n");
            $body = '';
            while (($line = fgets($client)) !== false && $line !== ".\r\n") {
                $body .= $line;
            }
            if (is_file('/tmp/reject-next')) {
                unlink('/tmp/reject-next');
                fwrite($client, "451 Temporary failure\r\n");
            } else {
                file_put_contents('/tmp/deliveries', json_encode([$recipient, $body], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
                fwrite($client, "250 OK\r\n");
            }
        } else {
            fwrite($client, "250 OK\r\n");
        }
    }
    fclose($client);
}
