<?php

declare(strict_types=1);

// One loopback listener per test. Publish its assigned port only after it is ready to accept requests.
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");

foreach (array_slice($argv, 1) as $step) {
    $connection = stream_socket_accept($server, 5);
    if ($connection === false) {
        exit(1);
    }
    stream_set_timeout($connection, 5);
    while (($line = fgets($connection)) !== "\r\n") {
        if ($line === false) {
            exit(1);
        }
    }

    [$status, $body] = match ($step) {
        'redirect' => ["302 Found\r\nLocation: /next", 'redirecting'],
        'retry' => ['503 Service Unavailable', 'maintenance'],
        'partial' => ['200 OK', 'incomplete'],
        'no-content' => ['204 No Content', ''],
        'cached' => ['304 Not Modified', ''],
        'empty' => ['200 OK', ''],
        'error' => ['400 Bad Request', 'bad'],
        'ok' => ['200 OK', 'ok'],
    };
    $length = $step === 'partial' ? 100 : strlen($body);
    fwrite($connection, "HTTP/1.1 {$status}\r\nContent-Length: {$length}\r\nConnection: close\r\n\r\n{$body}");
    fclose($connection);
}
