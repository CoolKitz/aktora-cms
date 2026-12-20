# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
# SPDX-License-Identifier: GPL-2.0-or-later

# The site the weekly ZAP scan attacks: Apache with mod_rewrite and the repository's .htaccess files, https with a
# self-signed certificate, PHP 8.2 (the oldest supported) with the extensions of the README, as on shared hosting.
FROM php:8.2-apache@sha256:1438346a49dbc8c81126814152c4d3d26ba812038049451a7ec07f176fce9962
RUN apt-get update && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev libzip-dev ssl-cert \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" gd zip \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers ssl \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'log_errors=On\nerror_log=/var/log/php_errors.log\nerror_reporting=E_ALL\n' > "$PHP_INI_DIR/conf.d/zz-aktora.ini" \
 && touch /var/log/php_errors.log && chown www-data /var/log/php_errors.log
COPY site.conf /etc/apache2/sites-available/000-default.conf
