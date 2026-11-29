<?php
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$token = $_GET['token'] ?? '';
if (!is_string($token) || !preg_match('/^[a-f0-9-]{36}$/i', $token)) {
    http_response_code(404);
    exit;
}
$db = new PDO('sqlite:/var/www/panel/db/panel.db');
$stmt = $db->prepare("SELECT u.username, u.uuid, d.domain_name, d.naive_sub FROM users u LEFT JOIN client_credentials cc ON cc.user_id = u.id LEFT JOIN domains d ON d.id = cc.domain_id AND d.ssl_status = 'active' WHERE u.uuid = ? AND u.role = 'client' AND u.status = 'active' AND (u.expires_at IS NULL OR u.expires_at >= datetime('now')) LIMIT 1");
$stmt->execute([$token]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/endpoint.php';
$paths = json_decode(@file_get_contents('/var/www/panel/db/paths.json'), true) ?: [];
$endpoint = panel_public_endpoint();
$port = $endpoint['port'];
// /tmp очищается при перезагрузке, поэтому запасной вариант - IP, сохранённый установщиком.
// Заданный в панели внешний адрес (DDNS-имя за роутером) важнее определённого IP.
$server = $endpoint['host'] ?: trim(@file_get_contents('/tmp/server_public_ip.txt') ?: '');
if (!$endpoint['host'] && !filter_var($server, FILTER_VALIDATE_IP)) $server = (string)($paths['public_ip'] ?? '');
if (!$endpoint['host'] && !filter_var($server, FILTER_VALIDATE_IP)) $server = $user['domain_name'] ?: '';
if (!$server) {
    http_response_code(503);
    exit('Public server address unavailable');
}
$xray = json_decode(@file_get_contents('/etc/xray/config.json'), true) ?: [];
$sni = 'yahoo.com';
$sid = '';
foreach ($xray['inbounds'] ?? [] as $inbound) {
    if (isset($inbound['streamSettings']['realitySettings'])) {
        $sni = $inbound['streamSettings']['realitySettings']['serverNames'][0] ?? $sni;
        $sid = $inbound['streamSettings']['realitySettings']['shortIds'][0] ?? '';
    }
}
$publicKey = trim(@file_get_contents('/etc/xray/public.key') ?: '');
$uuid = $user['uuid'];
$name = rawurlencode($user['username']);
$links = ["vless://{$uuid}@{$server}:{$port}?security=reality&sni=" . rawurlencode($sni) . "&pbk=" . rawurlencode($publicKey) . "&fp=chrome&type=tcp&flow=xtls-rprx-vision&sid=" . rawurlencode($sid) . "#Reality-{$name}"];
if ($user['domain_name']) {
    $domain = $user['domain_name'];
    $path = '/' . trim($paths['xhttp_path'] ?? 'xhttp', '/') . '/';
    $links[] = "vless://{$uuid}@{$server}:{$port}?security=tls&sni={$domain}&fp=chrome&type=xhttp&host={$domain}&path=" . rawurlencode($path) . "&alpn=h2#XHTTP-{$name}";
    $links[] = "naive+https://{$name}:{$uuid}@{$user['naive_sub']}:{$port}#Naive-{$name}";
    $hysteria = @file_get_contents('/etc/hysteria/config.yaml') ?: '';
    $obfs = preg_match('/password:\s*"([^"]+)"/', $hysteria, $match) ? $match[1] : '';
    // Hysteria 2 работает с сертификатом первого активного домена и отклоняет чужой SNI.
    $hysteriaSni = $db->query("SELECT domain_name FROM domains WHERE ssl_status = 'active' ORDER BY id LIMIT 1")->fetchColumn() ?: $domain;
    $links[] = "hysteria2://{$uuid}@{$server}:{$port}?obfs-password=" . rawurlencode($obfs) . "&security=tls&sni={$hysteriaSni}#Hysteria-{$name}";
    $mieruPassword = substr(str_replace('-', '', $uuid), 0, 16);
    $links[] = "mieru://{$name}:{$mieruPassword}@{$server}:{$port}?transport=TCP&multiplexing=MULTIPLEXING_LOW#Mieru-{$name}";
}
echo base64_encode(implode("\n", $links) . "\n");
