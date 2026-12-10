#!/usr/bin/env bash
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }
cat >/etc/systemd/system/assets-notifications.service <<'UNIT'
[Unit]
Description=Deliver Assets compliance notifications
[Service]
Type=oneshot
User=www-data
Group=www-data
WorkingDirectory=/var/www/assets
ExecStart=/usr/bin/php /var/www/assets/scripts/deliver-notifications.php
UNIT
cat >/etc/systemd/system/assets-notifications.timer <<'UNIT'
[Unit]
Description=Schedule Assets compliance notifications
[Timer]
OnCalendar=hourly
Persistent=true
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now assets-notifications.timer
systemctl status --no-pager assets-notifications.timer
