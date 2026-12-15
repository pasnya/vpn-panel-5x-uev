<?php
require_once __DIR__ . '/api/security.php';
require_once __DIR__ . '/api/endpoint.php';
panel_session();

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

if (!isset($_SESSION['logged_in'])) {
    $login_wait = (isset($_POST['login']) && isset($_POST['password'])) ? login_wait_seconds() : 0;
    if ($login_wait > 0) {
        http_response_code(429);
        $error = "Слишком много неудачных попыток. Подождите {$login_wait} с.";
    } elseif (isset($_POST['login']) && isset($_POST['password'])) {
        $db = new PDO('sqlite:/var/www/panel/db/panel.db');
        $stmt = $db->prepare("SELECT * FROM users WHERE username = :username AND role = 'admin'");
        $stmt->execute([':username' => $_POST['login']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user && password_verify($_POST['password'], $user['password'])) {
            login_record_success();
            session_regenerate_id(true);
            $_SESSION['logged_in'] = true;
            $_SESSION['username'] = $user['username'];
            header("Location: index.php");
            exit;
        } else {
            login_record_failure();
            $error = "Неверный логин или пароль";
        }
    }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Вход - VPN Panel</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="login-body">
    <div class="login-card">
        <img src="assets/logo.png" alt="Logo" class="logo" id="loginLogo">
        <h2>Вход в панель</h2>
        <?php if (isset($error)): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST" id="loginForm">
            <div class="fg">
                <label for="login">Логин администратора</label>
                <input type="text" id="login" name="login" required autocomplete="username" autofocus placeholder="admin">
            </div>
            <div class="fg">
                <label for="password">Пароль</label>
                <input type="password" id="password" name="password" required autocomplete="current-password" placeholder="••••••••">
            </div>
            <button type="submit" class="btn" id="btnLoginSubmit">Войти в панель</button>
        </form>
    </div>
</body>
</html>
<?php exit; }

/* ── Helpers ── */
// Число со словом в правильной форме: 1 клиент, 2 клиента, 5 клиентов, 21 клиент, 11 клиентов.
function ru_count(int $n, string $one, string $few, string $many): string {
    $mod100 = $n % 100;
    $mod10 = $n % 10;
    if ($mod100 >= 11 && $mod100 <= 14) return "$n $many";
    if ($mod10 === 1) return "$n $one";
    if ($mod10 >= 2 && $mod10 <= 4) return "$n $few";
    return "$n $many";
}

/* ── Data ── */
$db = new PDO('sqlite:/var/www/panel/db/panel.db');

$paths_file = '/var/www/panel/db/paths.json';
$admin_path = 'admin';
$admin_port = '8080';
$xhttp_path = 'xhttp';
if (file_exists($paths_file)) {
    $paths_data = json_decode(file_get_contents($paths_file), true);
    if (is_array($paths_data)) {
        $admin_path = $paths_data['admin_path'] ?? $admin_path;
        $admin_port = $paths_data['admin_port'] ?? $admin_port;
        $xhttp_path = $paths_data['xhttp_path'] ?? '';
    }
}
if (empty($xhttp_path)) {
    $xhttp_path = bin2hex(random_bytes(4));
    $paths_data = [
        'admin_path' => $admin_path,
        'admin_port' => $admin_port,
        'xhttp_path' => $xhttp_path
    ];
    @file_put_contents($paths_file, json_encode($paths_data, JSON_PRETTY_PRINT));
}

$domains = $db->query("SELECT * FROM domains ORDER BY domain_name")->fetchAll(PDO::FETCH_ASSOC);
$active_domains = array_values(array_filter($domains, static function ($d) { return $d['ssl_status'] === 'active'; }));
// Hysteria 2 работает с одним сертификатом - первого активного домена (см. rebuild_configs.php).
$hysteria_sni = (string)($db->query("SELECT domain_name FROM domains WHERE ssl_status = 'active' ORDER BY id LIMIT 1")->fetchColumn() ?: '');
$users = $db->query("
    SELECT u.id, u.username, u.uuid, u.status, u.traffic_limit, u.traffic_used, u.created_at, u.expires_at,
           cc.domain_id
    FROM users u
    LEFT JOIN client_credentials cc ON u.id = cc.user_id AND cc.domain_id IS NOT NULL
    WHERE u.role = 'client'
    GROUP BY u.id
")->fetchAll(PDO::FETCH_ASSOC);

$public_key = trim(@file_get_contents('/etc/xray/public.key'));
if (empty($public_key)) $public_key = '-';

$hysteria_config = @file_get_contents('/etc/hysteria/config.yaml');
$obfs_password = '';
if ($hysteria_config && preg_match('/password:\s*"([^"]+)"/', $hysteria_config, $m)) $obfs_password = $m[1];

$reality_sni = 'yahoo.com';
$reality_sid = '';
$xray_content = @file_get_contents('/etc/xray/config.json');
if ($xray_content) {
    $xray_cfg = json_decode($xray_content, true);
    if (isset($xray_cfg['inbounds'])) {
        foreach ($xray_cfg['inbounds'] as $inb) {
            if (isset($inb['streamSettings']['realitySettings']['serverNames'][0]))
                $reality_sni = $inb['streamSettings']['realitySettings']['serverNames'][0];
            if (isset($inb['streamSettings']['realitySettings']['shortIds'][0]))
                $reality_sid = $inb['streamSettings']['realitySettings']['shortIds'][0];
        }
    }
}

$endpoint = panel_public_endpoint();
$ip_server = '127.0.0.1';
$saved_ip = $paths_data['public_ip'] ?? '';
if (filter_var($saved_ip, FILTER_VALIDATE_IP)) $ip_server = $saved_ip;
$ip_cache_file = '/tmp/server_public_ip.txt';
if (file_exists($ip_cache_file) && (time() - filemtime($ip_cache_file) < 86400)) {
    $ip_server = trim(file_get_contents($ip_cache_file));
} else {
    $ch = curl_init('https://api.ipify.org');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $ext_ip = curl_exec($ch);
    
    if ($ext_ip && filter_var(trim($ext_ip), FILTER_VALIDATE_IP)) {
        $ip_server = trim($ext_ip);
        @file_put_contents($ip_cache_file, $ip_server);
    } else {
        $ip_server = filter_var($saved_ip, FILTER_VALIDATE_IP) ? $saved_ip : ($_SERVER['SERVER_ADDR'] ?? '127.0.0.1');
        if (strpos($ip_server, ':') !== false) {
            $ip_server = explode(':', $ip_server)[0];
        }
        if ($ip_server !== '127.0.0.1' && filter_var($ip_server, FILTER_VALIDATE_IP)) {
            @file_put_contents($ip_cache_file, $ip_server);
        }
    }
}
$has_domain = !empty($active_domains);

/* ── Service status ── */
$services = ['nginx', 'caddy', 'xray', 'mita', 'hysteria-server'];
$statuses = [];
foreach ($services as $srv) {
    $sub = trim(shell_exec("systemctl show -p SubState --value " . escapeshellarg($srv) . " 2>/dev/null"));
    $statuses[$srv] = ($sub === 'running') ? 'on' : (($sub === 'reloading') ? 'warn' : 'off');
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>VPN Dashboard - Панель управления</title>
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="wrap">

    <?php if (isset($_GET['pw_success'])): ?>
    <div class="alert alert-info" id="successPasswordAlert" style="margin-top: 15px; margin-bottom: 0;">
        <strong>Успешно!</strong> Пароль администратора успешно изменен.
    </div>
    <?php endif; ?>

    <?php if (isset($_GET['relay_sync_error'])): ?>
    <div class="alert alert-warn" style="margin-top:15px;margin-bottom:0">
        Изменение профиля сохранено. Прокладка пока недоступна для обновления; если связь не восстановится, её выход автоматически остановится в течение трёх минут.
    </div>
    <?php endif; ?>

    <?php if (isset($_GET['domain_dns_error'])): ?>
    <div class="alert alert-warn" style="margin-top:15px;margin-bottom:0">
        <strong>DNS ещё не настроен!</strong> Для <code><?= htmlspecialchars((string)$_GET['domain_dns_error']) ?></code> не найдена A-запись на IP <code><?= htmlspecialchars($ip_server) ?></code>. Создайте A-запись у регистратора или отметьте «Добавить без проверки DNS».
    </div>
    <?php endif; ?>

    <?php if (isset($_GET['domain_pending'])): ?>
    <div class="alert alert-info" style="margin-top:15px;margin-bottom:0">
        <strong>Домен поставлен в очередь.</strong> Выпуск SSL-сертификата займёт до 1–2 минут, страница обновится автоматически.
    </div>
    <?php endif; ?>

    <!-- Topbar -->
    <div class="topbar" id="mainTopbar">
        <div class="topbar-left">
            <img src="assets/logo.png" alt="VPN Logo" id="dashboardLogo">
            <div>
                <div class="topbar-title">VPN Panel</div>
                <div class="topbar-sub" id="serverIpInfo">IP: <?= htmlspecialchars($ip_server) ?></div>
            </div>
        </div>
        <div class="topbar-right">
            <span class="tag tag-info" id="badgeClientsCount"><?= ru_count(count($users), 'клиент', 'клиента', 'клиентов') ?></span>
            <span class="tag tag-info" id="badgeDomainsCount"><?= ru_count(count($domains), 'домен', 'домена', 'доменов') ?></span>
            <a href="?logout=1" class="btn btn-outline btn-sm" id="btnDashboardLogout">Выйти</a>
        </div>
    </div>

    <!-- Short first-run path; domain setup is available when additional protocols are needed. -->
    <div class="card wizard-card" id="wizardCard">
        <div class="section-title"><span class="icon">🚀</span> Быстрый старт</div>
        <p><strong>1.</strong> Введите название в разделе «Новый VPN-профиль» и нажмите «Создать профиль».</p>
        <p><strong>2.</strong> Панель сразу покажет ссылку и QR-код. Добавьте профиль в VPN-приложение.</p>
        <a class="btn btn-sm" href="#addClientCard">Создать первый профиль</a>
        <details style="margin-top:14px">
            <summary>Хочу подключить домен и дополнительные протоколы</summary>
            <p>Создайте A-записи для домена и поддомена NaiveProxy с IP <code><?= htmlspecialchars($ip_server) ?></code>. Затем добавьте домен в разделе ниже. После выпуска сертификата новые профили смогут использовать xHTTP, Hysteria 2 и NaiveProxy.</p>
            <a href="#addDomainCard">Перейти к домену</a>
        </details>
    </div>

    <!-- Separate OpenVPN relay server -->
    <div class="card" id="relayCard">
        <div class="section-title"><span class="icon">🔗</span> Сервер-прокладка</div>
        <p>Клиенты подключаются к прокладке по OpenVPN. Она передаёт трафик на этот VPN-сервер через доступный протокол.</p>
        <div id="relayNotConnected">
            <p>На втором VPS с Ubuntu запустите установщик. Он выдаст строку для связи.</p>
            <pre class="cfg-code-block">bash -c "$(curl -fsSL https://raw.githubusercontent.com/pasnya/vpn-panel-5x-uev/v0.9.11/proxy_panel/install.sh)"</pre>
            <div class="fg"><label for="relayPairCode">Строка подключения прокладки</label><input id="relayPairCode" type="password" autocomplete="off" placeholder="Вставьте строку из установщика"></div>
            <button type="button" class="btn" id="relayConnectButton" onclick="connectRelay()">Подключить прокладку</button>
        </div>
        <div id="relayConnected" hidden>
            <p id="relayStatusText">Проверка состояния…</p>
            <button type="button" class="btn btn-sm btn-outline" onclick="refreshRelayStatus()">Проверить</button>
            <button type="button" class="btn btn-sm btn-outline" onclick="disconnectRelay()">Отключить</button>
        </div>
        <div id="relayError" class="alert alert-warn" hidden></div>
    </div>

    <!-- Services -->
    <div class="card" id="servicesCard">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:16px;">
            <div class="section-title" style="margin:0">
                <span class="icon">⚙️</span> Статус системных служб
            </div>
            <button type="button" class="btn btn-sm btn-outline" id="btnHealthCheck" onclick="runHealthCheck()">🩺 Проверить здоровье сервера</button>
        </div>
        <div class="svc-grid" id="servicesGrid">
            <?php foreach ($statuses as $srv => $s): ?>
            <div class="svc-chip" id="svcChip-<?= $srv ?>">
                <div class="svc-left">
                    <span class="svc-dot <?= $s ?>" id="svcDot-<?= $srv ?>"></span>
                    <span class="svc-name"><?= strtoupper($srv === 'hysteria-server' ? 'Hysteria 2' : $srv) ?></span>
                </div>
                <button class="svc-btn" id="btnRestart-<?= $srv ?>" onclick="restartService('<?= $srv ?>')">Рестарт</button>
            </div>
            <?php endforeach; ?>
        </div>
        <div id="healthResult" style="margin-top:14px; display:none;"></div>
    </div>

    <!-- Users + Add Client -->
    <div class="cols">
        <div class="card" id="clientsCard">
            <div class="section-title">
                <span class="icon">👥</span> Управление клиентами
            </div>
            
            <!-- Search bar -->
            <div class="search-box">
                <input type="text" id="clientSearch" placeholder="Поиск клиента по имени...">
            </div>

            <?php if (empty($users)): ?>
                <div class="empty" id="clientsEmpty"><div class="empty-icon">👥</div>Список клиентов пуст</div>
            <?php else: ?>
            <div class="table-wrapper">
                <table id="clientsTable">
                    <thead>
                        <tr>
                            <th>Пользователь</th>
                            <th>Сокращённый UUID</th>
                            <th>Статус</th>
                            <th style="text-align: right;">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $u): ?>
                    <tr id="clientRow-<?= htmlspecialchars($u['username']) ?>">
                        <td><strong class="client-name"><?= htmlspecialchars($u['username']) ?></strong></td>
                        <td><code class="mono"><?= htmlspecialchars(substr($u['uuid'], 0, 8)) ?>…</code></td>
                        <td><span class="tag <?= $u['status'] === 'active' ? 'tag-ok' : 'tag-warn' ?>"><?= $u['status'] ?></span></td>
                        <td style="text-align: right;">
                            <div class="client-actions">
                                <button class="btn btn-sm" id="btnConfigs-<?= htmlspecialchars($u['username']) ?>" data-client-id="<?= (int)$u['id'] ?>" onclick="showConfigs('<?= htmlspecialchars($u['username']) ?>','<?= htmlspecialchars($u['uuid']) ?>','<?= $u['domain_id'] ?>',<?= htmlspecialchars(json_encode($active_domains), ENT_QUOTES, 'UTF-8') ?>,'<?= $public_key ?>','<?= $obfs_password ?>','<?= $reality_sni ?>','<?= $reality_sid ?>','<?= htmlspecialchars($xhttp_path) ?>')">Подключить</button>
                                <details class="client-edit-details"><summary class="btn btn-sm btn-outline">Изменить</summary>
                                    <form action="api/update_client.php" method="POST" class="client-edit-form">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <div class="fg">
                                            <label>Статус</label>
                                            <select name="status">
                                                <option value="active" <?= $u['status'] === 'active' ? 'selected' : '' ?>>Активен</option>
                                                <option value="disabled" <?= $u['status'] === 'disabled' ? 'selected' : '' ?>>Отключён</option>
                                            </select>
                                        </div>
                                        <div class="fg">
                                            <label>Действует до</label>
                                            <input type="date" name="expires_at" value="<?= htmlspecialchars($u['expires_at'] ? substr($u['expires_at'], 0, 10) : '') ?>">
                                        </div>
                                        <div class="fg">
                                            <label>Лимит Xray, ГиБ</label>
                                            <input type="number" step="0.1" min="0" name="traffic_limit_gb" value="<?= htmlspecialchars((string)round($u['traffic_limit'] / 1073741824, 1)) ?>">
                                        </div>
                                        <div class="client-usage">Использовано: <?= htmlspecialchars((string)round($u['traffic_used'] / 1073741824, 2)) ?> ГиБ</div>
                                        <button type="submit" class="btn btn-sm">Сохранить</button>
                                    </form>
                                </details>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card" id="addClientCard">
            <div class="section-title">
                <span class="icon">👤</span> Новый VPN-профиль
            </div>
            <form action="api/add_client.php" method="POST" id="formAddClient">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="fg">
                    <label for="inputClientName">Название профиля</label>
                    <input type="text" id="inputClientName" name="username" required maxlength="48" pattern="[a-zA-Z0-9_\-]+" placeholder="например, alex_vpn">
                </div>
                <p style="font-size:13px;color:var(--text-dim)">Понадобится только название. Панель сама выберет готовый домен; без домена создаст профиль Reality.</p>
                <details>
                    <summary>Выбрать домен вручную</summary>
                <div class="fg">
                    <label for="selectClientDomain">Привязать домен (для xhttp, Naive, Hysteria)</label>
                    <select id="selectClientDomain" name="domain_id">
                        <option value="auto">Автоматически</option>
                        <option value="">- Без домена (только Reality по IP) -</option>
                        <?php foreach ($active_domains as $d): ?>
                            <option value="<?= $d['id'] ?>"><?= htmlspecialchars($d['domain_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                </details>
                <?php if (!$has_domain): ?>
                <div class="alert alert-warn" style="font-size:12px; margin-bottom: 14px; padding: 10px 14px;" id="noDomainWarning">
                    Домен не добавлен. Будет доступен только протокол <strong>VLESS + Reality</strong>.<br>
                    Чтобы использовать остальные протоколы, сначала привяжите домен ниже.
                </div>
                <?php endif; ?>
                <button type="submit" class="btn" id="btnSubmitAddClient" style="width:100%; justify-content:center;">Создать профиль</button>
            </form>
        </div>
    </div>

    <!-- Configs panel (slides out/down when client clicked) -->
    <div id="configsPanel" class="configs-panel">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px;">
            <div class="section-title" style="margin:0" id="configTitle">
                <span class="icon">🔑</span> Конфигурации
            </div>
            <button class="btn btn-outline btn-sm" id="btnHideConfigs" onclick="document.getElementById('configsPanel').classList.remove('open')">Закрыть</button>
        </div>
        <div id="configsContent"></div>
    </div>

    <!-- Domains + Add Domain -->
    <div class="cols">
        <div class="card" id="domainsCard">
            <div class="section-title">
                <span class="icon">🌐</span> Подключённые домены
            </div>
            <?php if (empty($domains)): ?>
                <div class="empty" id="domainsEmpty"><div class="empty-icon">🌐</div>Домены отсутствуют</div>
            <?php else: ?>
            <div class="table-wrapper">
                <table id="domainsTable">
                    <thead>
                        <tr>
                            <th>Домен</th>
                            <th>Naive поддомен</th>
                            <th>SSL Статус</th>
                            <th>Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($domains as $d): ?>
                    <tr id="domainRow-<?= htmlspecialchars($d['domain_name']) ?>">
                        <td><strong><?= htmlspecialchars($d['domain_name']) ?></strong></td>
                        <td><code class="mono"><?= htmlspecialchars($d['naive_sub']) ?></code></td>
                        <td><span class="tag <?= $d['ssl_status'] === 'active' ? 'tag-ok' : 'tag-warn' ?>"><?= htmlspecialchars($d['ssl_status']) ?></span></td>
                        <td><?php if ($d['ssl_status'] === 'error'): ?><form action="api/add_domain.php" method="POST"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"><input type="hidden" name="domain" value="<?= htmlspecialchars($d['domain_name']) ?>"><input type="hidden" name="naive_sub" value="<?= htmlspecialchars($d['naive_sub']) ?>"><input type="hidden" name="decoy" value="<?= htmlspecialchars($d['decoy_type']) ?>"><button class="btn btn-sm" type="submit">Повторить</button></form><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card" id="addDomainCard">
            <div class="section-title">
                <span class="icon">➕</span> Добавить домен
            </div>
            <div class="alert alert-warn" id="dnsAlert">
                <strong>Важно!</strong> Перед добавлением обязательно создайте A-записи домена и поддомена, указав в качестве значения внешний IP сервера: <code><?= htmlspecialchars($ip_server) ?></code>.
            </div>
            <form action="api/add_domain.php" method="POST" id="formAddDomain">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="fg">
                    <label for="inputDomainName">Основной домен</label>
                    <input type="text" id="inputDomainName" name="domain" required placeholder="например, mysite.com">
                </div>
                <div class="fg">
                    <label for="inputNaiveSub">Поддомен для NaiveProxy</label>
                    <input type="text" id="inputNaiveSub" name="naive_sub" required placeholder="например, n.mysite.com">
                </div>
                <div class="fg">
                    <label for="selectDecoy">Тип сайта-заглушки (для маскировки)</label>
                    <select id="selectDecoy" name="decoy">
                        <option value="blog">Блог / Статьи</option>
                        <option value="portfolio">Портфолио</option>
                        <option value="landing">Простой лендинг</option>
                    </select>
                </div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
                    <button type="button" class="btn btn-sm btn-outline" id="btnCheckDomainDns" onclick="checkDomainDns()">Проверить DNS</button>
                    <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:var(--text-dim); margin:0; cursor:pointer;">
                        <input type="checkbox" name="force" value="1" style="width:auto"> Добавить без проверки DNS
                    </label>
                </div>
                <div id="domainDnsCheckResult" style="display:none; font-size:13px; margin-bottom:12px;"></div>
                <button type="submit" class="btn" id="btnSubmitAddDomain" style="width:100%; justify-content:center;">Поставить выпуск SSL в очередь</button>
            </form>
        </div>
    </div>

    <!-- Cloudflare WARP -->
    <div class="cols" id="warpSection" style="margin-top: 0;">
        <!-- Left: WARP Configuration -->
        <div class="card" id="warpControlCard">
            <div class="section-title">
                <span class="icon">🌀</span> Cloudflare WARP
            </div>
            
            <div id="warpUnregisteredView">
                <p style="color:var(--text-dim); margin-bottom: 20px;">
                    Cloudflare WARP не подключен. Вы можете автоматически зарегистрировать новое устройство в сети Cloudflare и использовать его для обхода блокировок или как основной канал выхода.
                </p>
                <button class="btn" id="btnWarpRegister" onclick="registerWarp()">Подключить Cloudflare WARP</button>
            </div>
            
            <div id="warpRegisteredView" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">
                    <div>
                        <span style="font-weight:600; font-family:var(--font-heading);">Состояние подключения</span>
                        <div style="font-size:12px; color:var(--text-dim); margin-top:2px;" id="warpStatusText">Проверка...</div>
                    </div>
                    <button class="btn btn-outline btn-sm" id="btnWarpToggle" onclick="toggleWarp()">Включить</button>
                </div>
                
                <div class="fg">
                    <label for="selectWarpMode">Режим маршрутизации трафика</label>
                    <select id="selectWarpMode" onchange="setWarpMode(this.value)">
                        <option value="smart">Умный (Smart) - только OpenAI/Netflix/ipify</option>
                        <option value="all">Глобальный (Global) - весь трафик через WARP</option>
                    </select>
                </div>
                
                <div style="display:flex; gap:12px; margin-top: 24px; border-top:1px solid rgba(255,255,255,0.05); padding-top:16px;">
                    <button class="btn btn-outline btn-sm" onclick="registerWarp()">Переподключить</button>
                    <button class="btn btn-outline btn-sm" style="border-color:var(--err); color:var(--err);" onclick="deleteWarp()">Удалить подключение</button>
                </div>
            </div>
        </div>

        <!-- Right: WARP Metadata -->
        <div class="card" id="warpInfoCard">
            <div class="section-title">
                <span class="icon">📋</span> Информация о подключении
            </div>
            <div id="warpInfoContent" style="display:flex; flex-direction:column; gap:12px;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <span style="color:var(--text-dim);">Статус:</span>
                    <span class="tag tag-warn" id="warpStatusBadge">Не подключен</span>
                </div>
                <div class="warp-meta-item" style="display:none; justify-content:space-between; align-items:center;">
                    <span style="color:var(--text-dim);">Device ID:</span>
                    <code class="mono" id="warpDeviceId">-</code>
                </div>
                <div class="warp-meta-item" style="display:none; justify-content:space-between; align-items:center;">
                    <span style="color:var(--text-dim);">Локальный IPv4:</span>
                    <code class="mono" id="warpIPv4">-</code>
                </div>
                <div class="warp-meta-item" style="display:none; justify-content:space-between; align-items:center;">
                    <span style="color:var(--text-dim);">Локальный IPv6:</span>
                    <code class="mono" id="warpIPv6">-</code>
                </div>
                <div class="warp-meta-item" style="display:none; justify-content:space-between; align-items:center;">
                    <span style="color:var(--text-dim);">Лицензия:</span>
                    <code class="mono" id="warpLicense">-</code>
                </div>
            </div>
        </div>
    </div>

    <!-- Cores & Security Settings -->
    <div class="cols">
        <!-- Cores -->
        <div class="card" id="coresCard" style="margin-top: 0;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
                <div class="section-title" style="margin:0">
                    <span class="icon">⚡</span> Ядра и протоколы
                </div>
                <button class="btn btn-sm" id="btn-check-cores" onclick="checkCores()">Проверить обновления</button>
            </div>
            <div id="coresList">
                <div class="cores-row" id="coreRow-panel">
                    <div class="cores-info">
                        <div class="cores-name">Панель 5x-uev</div>
                        <div class="cores-desc" id="panelUpdateMsg">Сама проверяет релизы раз в сутки</div>
                        <label class="cores-desc" style="display:flex;align-items:center;gap:6px;margin-top:4px;cursor:pointer">
                            <input type="checkbox" id="panelAutoUpdate" style="width:auto" onchange="setPanelAutoUpdate(this.checked)"> Обновлять автоматически
                        </label>
                    </div>
                    <span class="cores-ver" id="ver-panel"><?= htmlspecialchars(trim((string)@file_get_contents(__DIR__ . '/VERSION')) ?: '-') ?></span>
                    <button class="btn btn-sm btn-outline" id="btn-update-panel" disabled onclick="updatePanel()">Сначала проверьте</button>
                </div>
                <?php
                $cores = [
                    ['key'=>'xray',    'name'=>'Xray Core',    'desc'=>'Служба VLESS + Reality + xhttp'],
                    ['key'=>'hysteria','name'=>'Hysteria 2',   'desc'=>'Служба QUIC (UDP) с высокой скоростью'],
                    ['key'=>'mita',    'name'=>'Mita (Mieru)', 'desc'=>'Служба TCP мультиплексирования'],
                    ['key'=>'caddy',   'name'=>'Caddy',        'desc'=>'Служба NaiveProxy + forward_proxy'],
                ];
                foreach ($cores as $c): ?>
                <div class="cores-row" id="coreRow-<?= $c['key'] ?>">
                    <div class="cores-info">
                        <div class="cores-name"><?= $c['name'] ?></div>
                        <div class="cores-desc"><?= $c['desc'] ?></div>
                    </div>
                    <span class="cores-ver" id="ver-<?= $c['key'] ?>">-</span>
                    <button class="btn btn-sm btn-outline" id="btn-update-<?= $c['key'] ?>" disabled onclick="updateCore('<?= $c['key'] ?>')">Сначала проверьте</button>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Change Password -->
        <div class="card" id="logsCard">
            <div class="section-title"><span class="icon">📋</span> Журналы служб</div>
            <div class="logs-controls">
                <div class="fg">
                    <select id="logService" aria-label="Служба"><option>nginx</option><option>caddy</option><option>xray</option><option>mita</option><option>hysteria-server</option></select>
                </div>
                <button type="button" class="btn btn-sm" onclick="loadLogs()">Показать последние 100 строк</button>
            </div>
            <pre id="logsContent" style="white-space:pre-wrap;max-height:350px;overflow:auto"></pre>
        </div>

        <div class="card" id="backupCard">
            <div class="section-title"><span class="icon">💾</span> Резервная копия</div>
            <p>Архив содержит учётные данные и ключи. Храните его в защищённом месте.</p>
            <a class="btn btn-sm" href="api/backup.php">Скачать копию</a>
            <form action="api/restore.php" method="POST" enctype="multipart/form-data" style="margin-top:16px">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="fg">
                    <label for="inputBackupFile">Восстановить на этом сервере</label>
                    <input type="file" id="inputBackupFile" name="backup" accept=".zip,application/zip" required>
                </div>
                <button type="submit" class="btn btn-sm">Восстановить</button>
            </form>
        </div>

        <!-- Change Password -->
        <div class="card" id="endpointCard">
            <div class="section-title">
                <span class="icon">🏠</span> Адрес для подключения
            </div>
            <p>Нужно, если сервер стоит дома за роутером. Укажите DDNS-имя вместо меняющегося IP и внешний порт, который роутер пробрасывает на порт 443 сервера (TCP, а для Hysteria 2 ещё и UDP). Ссылки и подписка будут строиться с ними. Пусто - IP сервера и порт 443.</p>
            <?php if (isset($_GET['endpoint_saved'])): ?><div class="alert alert-info">Сохранено. Добавьте профили в VPN-приложения заново: старые ссылки ведут на прежний адрес. Подписка обновится сама.</div><?php endif; ?>
            <form action="api/set_endpoint.php" method="POST" id="formEndpoint">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="fg"><label for="inputPublicHost">Внешний адрес</label><input type="text" id="inputPublicHost" name="public_host" maxlength="253" value="<?= htmlspecialchars($endpoint['host']) ?>" placeholder="<?= htmlspecialchars($ip_server) ?>"></div>
                <div class="fg"><label for="inputPublicPort">Внешний порт</label><input type="number" id="inputPublicPort" name="public_port" min="1" max="65535" value="<?= (int)$endpoint['port'] ?>"></div>
                <button type="submit" class="btn" id="btnSubmitEndpoint" style="width:100%; justify-content:center;">Сохранить</button>
            </form>
        </div>

        <div class="card" id="changePasswordCard">
            <div class="section-title">
                <span class="icon">🔒</span> Безопасность
            </div>
            <form action="api/change_password.php" method="POST" id="formChangePassword">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="fg"><label for="inputCurrentPassword">Текущий пароль</label><input type="password" id="inputCurrentPassword" name="current_password" required autocomplete="current-password"></div>
                <div class="fg">
                    <label for="inputNewPassword">Новый пароль администратора</label>
                    <input type="password" id="inputNewPassword" name="new_password" required minlength="12" placeholder="минимум 12 символов">
                </div>
                <button type="submit" class="btn" id="btnSubmitChangePassword" style="width:100%; justify-content:center;">Изменить пароль</button>
            </form>
        </div>
    </div>

</div>
<script>window.panelServerIp = <?= json_encode($endpoint['host'] ?: $ip_server, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; window.panelPublicPort = <?= (int)$endpoint['port'] ?>;</script>
<script>window.panelHysteriaSni = <?= json_encode($hysteria_sni, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script>window.justCreatedClientId = <?= isset($_GET['created']) ? (int)$_GET['created'] : 0 ?>; window.relayConnected = <?= is_file('/var/www/panel/db/proxy_panel.json') ? 'true' : 'false' ?>;</script>
<script src="assets/js/qrcode.min.js"></script>
<script src="assets/js/main.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/main.js') ?>"></script>
<?php if (count(array_filter($domains, static function ($d) { return in_array($d['ssl_status'], ['requesting', 'issuing'], true); })) > 0): ?>
<script>setTimeout(() => location.reload(), 15000);</script>
<?php endif; ?>
</body>
</html>
