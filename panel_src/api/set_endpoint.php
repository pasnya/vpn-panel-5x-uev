<?php
declare(strict_types=1);
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/endpoint.php';
require_admin(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$host = strtolower(trim((string)($_POST['public_host'] ?? '')));
$port = trim((string)($_POST['public_port'] ?? ''));
$port = $port === '' ? 443 : (ctype_digit($port) ? (int)$port : 0);
if ($host !== '' && !panel_valid_host($host)) {
    http_response_code(400);
    exit('Адрес должен быть доменом (например, home.example.com) или IPv4.');
}
if ($port < 1 || $port > 65535) {
    http_response_code(400);
    exit('Порт должен быть числом от 1 до 65535.');
}

$fp = fopen(PANEL_PATHS_FILE, 'c+');
if (!$fp || !flock($fp, LOCK_EX)) {
    http_response_code(500);
    exit('Не удалось открыть настройки панели.');
}
$paths = json_decode((string)stream_get_contents($fp), true) ?: [];
if ($host === '') unset($paths['public_host']); else $paths['public_host'] = $host;
if ($port === 443) unset($paths['public_port']); else $paths['public_port'] = $port;
ftruncate($fp, 0);
rewind($fp);
fwrite($fp, json_encode($paths, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
fflush($fp);
flock($fp, LOCK_UN);
fclose($fp);

header('Location: ../index.php?endpoint_saved=1#endpointCard');
