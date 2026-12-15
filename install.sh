#!/usr/bin/env bash
# Подготовка веб-установщика (или автоматическая установка при флаге --auto).
# Флаг --update обновляет уже установленную панель до последнего релиза.
set -euo pipefail

PANEL_REF=${PANEL_REF:-v0.9.11}
INSTALLER_DIR=/opt/vpn-panel-installer
INSTALLER_PORT=8444
BASE_URL="https://raw.githubusercontent.com/pasnya/vpn-panel-5x-uev/${PANEL_REF}"
AUTO_INSTALL=${AUTO_INSTALL:-0}
UPDATE_ONLY=0

for arg in "$@"; do
    case "$arg" in
        --auto) AUTO_INSTALL=1 ;;
        --update) UPDATE_ONLY=1 ;;
    esac
done

[[ $EUID -eq 0 ]] || { echo 'Запустите команду от root (sudo).' >&2; exit 1; }
if [[ "$UPDATE_ONLY" == "1" ]]; then
    # Серверам до v0.9.8 ставим обновлятор вручную, дальше панель обновляется сама.
    [[ -e /var/www/panel/db/panel.db ]] || { echo 'Панель не установлена: запустите команду без --update.' >&2; exit 1; }
    tmp_update=$(mktemp)
    trap 'rm -f "$tmp_update"' EXIT
    curl -fsSL --retry 3 "$BASE_URL/panel_src/panel_update.sh" -o "$tmp_update"
    bash -n "$tmp_update"
    bash "$tmp_update" apply
    exit
fi
[[ ! -e /var/www/panel/db/panel.db ]] || { echo 'Панель уже установлена. Веб-установщик предназначен для нового сервера.' >&2; exit 1; }
. /etc/os-release
[[ $ID == ubuntu && $VERSION_ID =~ ^(20\.04|22\.04|24\.04|26\.04)$ ]] || { echo 'Нужна Ubuntu 20.04, 22.04, 24.04 или 26.04.' >&2; exit 1; }
case "$(uname -m):$VERSION_ID" in
    x86_64:*|aarch64:22.04|aarch64:24.04|aarch64:26.04) ;;
    *) echo 'Неподдерживаемая архитектура для этой версии Ubuntu.' >&2; exit 1 ;;
esac
for tool in curl python3 openssl systemctl; do
    command -v "$tool" >/dev/null || { echo "На сервере отсутствует $tool." >&2; exit 1; }
done

install -d -m 700 "$INSTALLER_DIR"
if [[ ! -s "$INSTALLER_DIR/token" ]]; then
    openssl rand -hex 32 > "$INSTALLER_DIR/token"
    chmod 600 "$INSTALLER_DIR/token"
fi

tmp_script=$(mktemp "$INSTALLER_DIR/full_install.sh.XXXXXX")
tmp_web=$(mktemp "$INSTALLER_DIR/web_installer.py.XXXXXX")
trap 'rm -f "$tmp_script" "$tmp_web"' EXIT
curl -fsSL --retry 3 "$BASE_URL/full_install.sh" -o "$tmp_script"
curl -fsSL --retry 3 "$BASE_URL/web_installer.py" -o "$tmp_web"
bash -n "$tmp_script"
python3 -m py_compile "$tmp_web"
install -m 700 "$tmp_script" "$INSTALLER_DIR/full_install.sh"
install -m 700 "$tmp_web" "$INSTALLER_DIR/web_installer.py"

if [[ "$AUTO_INSTALL" == "1" ]]; then
    echo "Запуск автоматической установки в консоли..."
    exec /usr/bin/bash "$INSTALLER_DIR/full_install.sh"
fi

if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
    if ! ufw status | grep -qE "${INSTALLER_PORT}/tcp\s+ALLOW"; then
        ufw allow "${INSTALLER_PORT}/tcp" comment "vpn-panel-installer" >/dev/null 2>&1 || true
        touch "$INSTALLER_DIR/ufw_opened"
    fi
fi

if [[ ! -s "$INSTALLER_DIR/tls.crt" || ! -s "$INSTALLER_DIR/tls.key" ]]; then
    openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 30 \
        -keyout "$INSTALLER_DIR/tls.key" -out "$INSTALLER_DIR/tls.crt" \
        -subj '/CN=VPN Panel Installer' >/dev/null 2>&1
    chmod 600 "$INSTALLER_DIR/tls.key"
fi

cat > /etc/systemd/system/vpn-panel-installer.service <<'SYSTEMD'
[Unit]
Description=Temporary VPN Panel web installer
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
Environment=HOME=/root
ExecStart=/usr/bin/python3 /opt/vpn-panel-installer/web_installer.py
WorkingDirectory=/opt/vpn-panel-installer
Restart=on-failure
RestartSec=2
UMask=0077

[Install]
WantedBy=multi-user.target
SYSTEMD
systemctl daemon-reload
systemctl enable --now vpn-panel-installer.service >/dev/null

IP=$(curl -4fsS --max-time 8 https://api.ipify.org || true)
[[ $IP =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || IP='IP_СЕРВЕРА'
TOKEN=$(cat "$INSTALLER_DIR/token")
echo
echo 'Веб-установщик готов. Откройте ссылку в браузере:'
echo "https://${IP}:${INSTALLER_PORT}/?token=${TOKEN}"
echo
echo "Откройте входящий TCP-порт ${INSTALLER_PORT}, если на сервере включён сетевой экран."
echo 'Сертификат временный и самоподписанный: браузер покажет предупреждение.'
echo 'Полная установка начнётся только после подтверждения на странице.'
