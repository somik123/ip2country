#!/bin/sh

echo "Applying settings..."
# Token needed for updates over HTTP. Kept outside the web root.
rm -rf /run/ip2country
if [ -n "$UPDATE_TOKEN" ]; then
    install -d -m 750 -o root -g www-data /run/ip2country
    install -m 640 -o root -g www-data /dev/null /run/ip2country/update_token
    printf '%s' "$UPDATE_TOKEN" > /run/ip2country/update_token
else
    echo "UPDATE_TOKEN is not set, updates over HTTP are disabled."
fi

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

echo "Setting permissions..."
chown -R www-data:www-data /var/www/html

echo "Starting services..."
service php8.5-fpm start
nginx -g "daemon off;" &

echo "Running initial setup..."
runuser -u www-data -- php /var/www/html/index.php setup \
    || echo "Setup failed. It will be tried again in 6 hours."

# Weekly update. Uses the age of the database, so restarting the container does not reset it.
while sleep 6h; do
    if [ -z "$(find /var/www/html/db/ip2country.sqlite -mmin -10080 2>/dev/null)" ]; then
        echo "Running weekly update..."
        runuser -u www-data -- php /var/www/html/index.php update
    fi
done &

echo "Monitoring logs..."
tail -s 1 /var/log/nginx/*.log -f
