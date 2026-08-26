# Image de développement. L'image de production (multi-étages, sans dev deps)
# arrive avec MVP-25.
FROM dunglas/frankenphp:1-php8.3

RUN install-php-extensions \
    pdo_pgsql \
    intl \
    opcache \
    zip

COPY --from=composer/composer:2-bin /composer /usr/bin/composer

# Pas de mode worker en dev : le code est monté en volume, on veut le rechargement.
ENV SERVER_NAME=:80

WORKDIR /app
