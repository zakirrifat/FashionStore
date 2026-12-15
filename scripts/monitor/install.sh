#!/usr/bin/env bash
# Installs (or updates) the FashionStore monitor service. Run ON THE SERVER as root, from the app folder:
#   sudo bash scripts/monitor/install.sh
# Safe to run again. Undo: see "Rollback" in docs/MONITORING.md.
set -euo pipefail
APP=/var/www/fashionstore
cd "$APP"

grep -q '^TELEGRAM_BOT_TOKEN=.\+' .env || { echo "Set TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID in $APP/.env first." >&2; exit 1; }
grep -q '^TELEGRAM_CHAT_ID=.\+' .env || { echo "Set TELEGRAM_CHAT_ID in $APP/.env first." >&2; exit 1; }

echo "--> Lock down .env (root may write, the website/monitor user may only read)"
chown root:www-data .env
chmod 640 .env

echo "--> Folders the monitor writes to"
install -d -o www-data -g www-data -m 770 storage/app/monitoring storage/app/monitoring/spool storage/framework/cache/monitoring
chown -R www-data:www-data storage/logs

echo "--> Config cache"
php artisan config:cache >/dev/null
chown -R www-data:www-data bootstrap/cache

echo "--> Telegram check"
sudo -u www-data php artisan telegram:test

echo "--> systemd units"
install -m 644 deploy/systemd/fashionstore-monitor.service /etc/systemd/system/
install -m 644 deploy/systemd/fashionstore-monitor-failed.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable fashionstore-monitor.service
systemctl restart fashionstore-monitor.service
sleep 3
systemctl --no-pager --lines=5 status fashionstore-monitor.service
