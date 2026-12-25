<?php

declare(strict_types=1);

// Serves one HTML page over HTTPS with the given self-signed certificate.
// Usage: php server.php <address> <pem-file>

// Pest includes every file under tests/, so only serve when run as a script.
if (! isset($argv[2]) || realpath($argv[0]) !== __FILE__) {
    return;
}

[, $address, $pem] = $argv;

$context = stream_context_create(['ssl' => ['local_cert' => $pem]]);
$server = stream_socket_server("tls://$address", $errorCode, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "$errorMessage ($errorCode)\n");

    exit(1);
}

fwrite(STDOUT, "Listening on https://$address\n");

$body = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>HTTPS fixture</title></head>'
    .'<body><h1>Self-signed HTTPS fixture page</h1></body></html>';

while (true) {
    // A client that rejects the certificate aborts the handshake, so accept fails; keep serving.
    $connection = @stream_socket_accept($server, -1);

    if ($connection === false) {
        continue;
    }

    // An idle connection, such as a browser preconnect, must not block the next one.
    stream_set_timeout($connection, 5);

    while (($line = fgets($connection)) !== false && mb_trim($line) !== '') {
        // Skip the request line and headers.
    }

    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: ".mb_strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    fclose($connection);
}
