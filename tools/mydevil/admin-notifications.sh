#!/bin/sh
# One minute cron: outbox only; no model, CV processing, publication or customer email.
set -eu
umask 077
app_dir="$HOME/apps/work-look/current"
log_file="$HOME/apps/work-look/shared/var/log/admin-notifications.log"
exec /usr/local/bin/php84 "$app_dir/bin/console" app:admin-notifications:send --limit=20 --env=prod --no-debug >> "$log_file" 2>&1
