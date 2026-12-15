#!/usr/bin/env bash
# Fallback alert, started by systemd when the monitor service has failed (see fashionstore-monitor-failed.service).
# Reads the bot token from the app's .env and passes it to curl on stdin, never on the command line.
set -u
ENV_FILE=/var/www/fashionstore/.env

read_env() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }

TOKEN=$(read_env TELEGRAM_BOT_TOKEN)
CHAT=$(read_env TELEGRAM_CHAT_ID)
[ -n "$TOKEN" ] && [ -n "$CHAT" ] || { echo "Telegram not configured in $ENV_FILE" >&2; exit 0; }

NOW=$(TZ=Asia/Dhaka date '+%d %b %Y, %H:%M:%S (Asia/Dhaka)')
TEXT="🚨 CRITICAL · FashionStore monitor service stopped

The server monitor on $(hostname) crashed repeatedly and systemd gave up restarting it.
Server, website and database alerts are OFF until it is fixed.

Check: journalctl -u fashionstore-monitor -n 50
Restart: systemctl reset-failed fashionstore-monitor && systemctl start fashionstore-monitor

🕒 $NOW"

printf 'url = "https://api.telegram.org/bot%s/sendMessage"\n' "$TOKEN" |
    curl -sS --max-time 15 -K - --data-urlencode "chat_id=$CHAT" --data-urlencode "text=$TEXT" -o /dev/null -w '%{http_code}\n'
