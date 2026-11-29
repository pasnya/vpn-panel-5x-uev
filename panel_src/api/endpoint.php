<?php
declare(strict_types=1);

// Внешний адрес и порт, которые попадают в ссылки подключения. Нужны, когда сервер
// стоит за роутером: роутер пробрасывает, например, внешний 8080 на 443 сервера,
// а у домашнего IP вместо адреса - DDNS-имя. По умолчанию: определённый IP и порт 443.
const PANEL_PATHS_FILE = '/var/www/panel/db/paths.json';

function panel_valid_host(string $host): bool {
    return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        || (bool)preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $host);
}

/** @return array{host: string, port: int} host пустой - адрес не задан, использовать IP сервера. */
function panel_public_endpoint(): array {
    $paths = json_decode((string)@file_get_contents(PANEL_PATHS_FILE), true) ?: [];
    $host = (string)($paths['public_host'] ?? '');
    $port = (int)($paths['public_port'] ?? 443);
    return [
        'host' => panel_valid_host($host) ? $host : '',
        'port' => $port >= 1 && $port <= 65535 ? $port : 443,
    ];
}
