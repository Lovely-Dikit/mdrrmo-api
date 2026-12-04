
FROM php:8.3-apache

# Install PostgreSQL development dependencies and PHP PDO driver
RUN apt-get update \
   && apt-get install -y --no-install-recommends libpq-dev \
   && docker-php-ext-install pdo_pgsql \
   && a2enmod rewrite \
   && rm -rf /var/lib/apt/lists/*

# Apache document root
ENV APACHE_DOCUMENT_ROOT=/var/www/html

# Copy public API files into Apache's document root
COPY public/ /var/www/html/

# Keep application/database code outside the public web directory
COPY src/ /var/www/src/

# Configure PHP multipart upload limits
# Application enforces the exact 5 MiB image limit
RUN printf '%s\n' \
   'file_uploads=On' \
   'upload_max_filesize=6M' \
   'post_max_size=8M' \
   'max_file_uploads=5' \
   'memory_limit=192M' \
   'max_execution_time=60' \
   > /usr/local/etc/php/conf.d/mdrrmo-uploads.ini

# Configure Apache to listen on Render's assigned port
RUN printf '%s\n' \
   '#!/bin/sh' \
   'set -eu' \
   'PORT="${PORT:-10000}"' \
   'sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf' \
   'sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf' \
   'exec apache2-foreground' \
   > /usr/local/bin/render-entrypoint \
   && chmod +x /usr/local/bin/render-entrypoint

EXPOSE 10000

CMD ["/usr/local/bin/render-entrypoint"]
