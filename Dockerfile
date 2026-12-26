# Flowstack (AGPL-3.0-or-later). Se DOCKER.md.
# 8.4 och inte 8.5: koden anropar funktioner som är utfasade i 8.5.
FROM php:8.4-apache-trixie

# qpdf används av src/esign_pdf_normalize.php.
RUN apt-get update \
 && apt-get install -y --no-install-recommends qpdf libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl gd zip opcache \
 && a2enmod rewrite headers remoteip \
 && rm -rf /var/lib/apt/lists/* \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-flowstack.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf

COPY . /var/www/html

# Koden ägs av root. Bara data/ och privat/ är skrivbara. Nya namngivna volymer ärver ägare och rättigheter härifrån.
RUN install -d -o www-data -g www-data -m 0750 /var/www/privat \
 && chown -R www-data:www-data /var/www/html/data \
 && chmod 0750 /var/www/html/data

USER www-data
EXPOSE 8080
