#!/bin/sh
# docker run ... stackwart:local              -> the dashboard (http://localhost:8099)
# docker run ... stackwart:local scheduler    -> the background checks + notifications
set -e

export CONFIG_PATH="${CONFIG_PATH:-/config/config.yaml}"
export SECRETS_FILE="${SECRETS_FILE:-/config/secrets.env}"
mkdir -p /data /config

# First start: a cautious default config (monitor only - nothing is changed
# until the user decides) and an empty secrets.env template. They are the
# user's files from then on and are never overwritten.
if [ ! -f "$CONFIG_PATH" ]; then
    # the backup volume of THIS installation (docker-compose.example.yml sets UT_BACKUP_VOLUME)
    if sed "s|^  volume_name: .*|  volume_name: \"${UT_BACKUP_VOLUME:-stackwart-backups}\"|" /opt/stackwart/config.default.yaml > "$CONFIG_PATH"; then
        echo "[stackwart] created $CONFIG_PATH with the default settings" >&2
    else
        echo "[stackwart] WARNING: could not create $CONFIG_PATH (is /config writable?)" >&2
    fi
fi
if [ ! -f "$SECRETS_FILE" ]; then
    if cp /opt/stackwart/secrets.env.example "$SECRETS_FILE" && chmod 600 "$SECRETS_FILE" 2>/dev/null; then
        echo "[stackwart] created $SECRETS_FILE (template for API keys)" >&2
    else
        echo "[stackwart] note: $SECRETS_FILE was not created (not writable?) - API keys can also be passed as environment variables" >&2
    fi
fi
echo "[stackwart] your files: $CONFIG_PATH (starting values) and $SECRETS_FILE (API keys)." >&2
echo "[stackwart] On the host this is the folder mounted at /config (./config in docker-compose.example.yml). Settings saved in the dashboard override config.yaml." >&2

case "${1:-dashboard}" in
    dashboard)
        php-fpm -R -D
        exec nginx -g 'daemon off;'
        ;;
    scheduler)
        exec php /var/www/html/bin/scheduler.php "$CONFIG_PATH"
        ;;
    *)
        exec "$@"
        ;;
esac
