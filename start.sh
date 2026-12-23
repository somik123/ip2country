#!/bin/sh

# Prints a message with the date and time in front
log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') $*"
}

# Puts the date and time in front of every line it reads
timestamp() {
    while IFS= read -r line; do
        log "$line"
    done
}

log "Applying settings..."
# Token needed for updates over HTTP. Kept outside the web root.
rm -rf /run/ip2country
if [ -n "$UPDATE_TOKEN" ]; then
    install -d -m 750 -o root -g www-data /run/ip2country
    install -m 640 -o root -g www-data /dev/null /run/ip2country/update_token
    printf '%s' "$UPDATE_TOKEN" > /run/ip2country/update_token
else
    log "UPDATE_TOKEN is not set, updates over HTTP are disabled."
fi

# PHP-FPM does not pass the container's environment on, so set LOG_LOOKUPS for it here
case "$LOG_LOOKUPS" in
    false|False|FALSE|0|no|off) LOG_LOOKUPS=false ;;
    *) LOG_LOOKUPS=true ;;
esac
printf '[www]\nenv[LOG_LOOKUPS] = "%s"\n' "$LOG_LOOKUPS" > /etc/php/8.5/fpm/pool.d/zz-ip2country.conf
log "Lookup logging: $LOG_LOOKUPS"

# Proxies whose X-Forwarded-For header is used to find the client IP. Default: all.
PROXY_CONF=/etc/nginx/conf.d/trusted-proxies.conf
{
    for proxy in $(echo "${TRUSTED_PROXIES:-0.0.0.0/0,::/0}" | tr ',' ' '); do
        echo "set_real_ip_from $proxy;"
    done
    echo "real_ip_header X-Forwarded-For;"
    echo "real_ip_recursive on;"
} > "$PROXY_CONF"
nginx -t -q || exit 1

log "Setting permissions..."
chown -R www-data:www-data /var/www/html

log "Starting PHP-FPM..."
# Started directly, not with "service", which would drop the environment (TZ)
install -d -o www-data -g www-data /run/php
php-fpm8.5 --daemonize || exit 1

# Initial setup, then the weekly update, in the background while nginx serves requests.
# The update uses the age of the database, so restarting the container does not reset it.
{
    echo "Running initial setup..."
    runuser -u www-data -- php /var/www/html/index.php setup \
        || echo "Setup failed. It will be tried again in 6 hours."
    echo "Initial setup finished."
    while sleep 6h; do
        if [ -z "$(find /var/www/html/db/ip2country.sqlite -mmin -10080 2>/dev/null)" ]; then
            echo "Running weekly update..."
            runuser -u www-data -- php /var/www/html/index.php update
        fi
    done
} 2>&1 | timestamp &

# nginx becomes the main process: docker stop reaches it, and the container ends if it dies
log "Starting nginx..."
exec nginx -g "daemon off;"
