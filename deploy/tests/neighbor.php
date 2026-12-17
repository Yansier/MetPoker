<?php

declare(strict_types=1);

header('Content-Type: application/json');
$fpm = @stream_socket_client('unix:///run/metpoker-fpm/http.sock', timeout: 2);
$gateway = @stream_socket_client('unix:///run/metpoker-gateway/http.sock', timeout: 2);
$denied = false;
if ($gateway !== false) {
    stream_set_timeout($gateway, 2);
    fwrite($gateway, "GET /api/v1/auth/me HTTP/1.1\r\nHost: metpoker.test\r\nConnection: close\r\n\r\n");
    $denied = str_contains((string) fgets($gateway), ' 403 ');
    fclose($gateway);
}
if ($fpm !== false) {
    fclose($fpm);
}
echo json_encode([
    'uid' => posix_geteuid(),
    'fpm_blocked' => $fpm === false,
    'gateway' => $gateway === false ? 'stopped' : ($denied ? 'denied' : 'reachable'),
], JSON_THROW_ON_ERROR);
