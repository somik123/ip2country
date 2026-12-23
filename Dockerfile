# Use ubuntu 26.04
FROM ubuntu:26.04 AS base

# Set required environmental variables
ENV DEBIAN_FRONTEND=noninteractive
ENV TZ=Asia/Singapore
ENV PHP_VERSION=8.5
# Log every lookup (caller, IP, result) to the container console. Set to false to turn off.
ENV LOG_LOOKUPS=true

# Install dependencies
RUN apt update \
    && apt install -y software-properties-common curl zip nginx nano sqlite3 \
    && apt install -y \
        php${PHP_VERSION}-sqlite3 \
        php${PHP_VERSION}-mbstring \
        php${PHP_VERSION}-fpm \
        php${PHP_VERSION}-gmp \
        php${PHP_VERSION}-zip \
    && apt clean all \
    && rm -rf /var/lib/apt/lists/* /var/tmp/*

# Copy startup file
COPY start.sh /start.sh

# Copy app files
ADD index.php favicon.ico /var/www/html/
ADD ico /var/www/html/ico/

WORKDIR /var/www/html

RUN chmod +x /start.sh \
    && mkdir -p /var/www/html/db \
    && chown -R www-data:www-data /var/www/html \
    && sed -i -e "s/server_tokens off\;/server_tokens off\;\\n        client_max_body_size 500M\;/g" /etc/nginx/nginx.conf \
    && echo \
"server { \n\
    listen 80 default_server; \n\
    listen [::]:80 default_server; \n\
    root /var/www/html; \n\
    index index.php index.html index.htm index.nginx-debian.html; \n\
    server_name _; \n\
    location ~ ^/api/([a-zA-Z0-9]+)(?:/([a-zA-Z0-9:=\+\.\-]+))?$ { \n\
        rewrite ^/api/([a-zA-Z0-9]+)(?:/([a-zA-Z0-9:=\+\.\-]+))?$ /index.php?mode=\$1&ip=\$2 last; \n\
    } \n\
    location ^~ /db/ { \n\
        return 404; \n\
    } \n\
    location / { \n\
            try_files \$uri \$uri/ =404; \n\
    } \n\
    location ~ \.php$ { \n\
           include snippets/fastcgi-php.conf; \n\
           fastcgi_pass unix:/run/php/php${PHP_VERSION}-fpm.sock; \n\
    } \n\
}" > /etc/nginx/sites-available/default \
    && echo "\n\n\
short_open_tag = On \n\
display_errors = Off \n\
error_reporting = E_ALL & ~E_DEPRECATED \n\
log_errors = On \n\
output_buffering = Off \n\
date.timezone = \"Asia/Singapore\" \n\
upload_max_filesize = 50M \n\
post_max_size = 50M \n\
memory_limit = 128M \n" >> /etc/php/${PHP_VERSION}/fpm/php.ini \
    && sed -i -e "s/^pm.max_children = .*/pm.max_children = 10/" /etc/php/${PHP_VERSION}/fpm/pool.d/www.conf

# Logs go to the container console (docker logs), not to files
RUN ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log \
    && echo "fastcgi.logging = 0" >> /etc/php/${PHP_VERSION}/fpm/php.ini \
    && sed -i -e "s|^error_log = .*|error_log = /proc/1/fd/2|" /etc/php/${PHP_VERSION}/fpm/php-fpm.conf \
    && sed -i -e "s/^;catch_workers_output = .*/catch_workers_output = yes/" \
        -e "s/^;decorate_workers_output = .*/decorate_workers_output = no/" \
        /etc/php/${PHP_VERSION}/fpm/pool.d/www.conf

EXPOSE 80

# nginx is the main process; SIGQUIT lets it finish open requests before it stops
STOPSIGNAL SIGQUIT

CMD ["sh", "/start.sh"]