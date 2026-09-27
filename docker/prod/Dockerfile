# syntax=docker/dockerfile:1

# Image de production (MVP-25, #26) : multi-étages, sans dépendances de
# développement, et construite aussi bien pour **arm64** — la VM Oracle Cloud
# Always Free, Ampere A1 — que pour amd64, le VPS de repli. L'image de
# développement, qui monte le code en volume, vit dans `docker/dev`.

FROM dunglas/frankenphp:1-php8.3 AS base

RUN install-php-extensions \
    pdo_pgsql \
    intl \
    opcache \
    zip

# `curl` sert au healthcheck du conteneur (compose.prod.yaml).
RUN apt-get update \
 && apt-get install -y --no-install-recommends curl \
 && rm -rf /var/lib/apt/lists/*

# Posé dès l'étape de base, donc valable au build comme à l'exécution : le
# noyau compilé dans l'image doit être celui de production. Aucun secret ici —
# ils viennent des vraies variables d'environnement, que Dotenv laisse gagner
# sur le `.env` versionné.
ENV APP_ENV=prod \
    APP_DEBUG=0

WORKDIR /app

FROM base AS builder

COPY --from=composer/composer:2-bin /composer /usr/bin/composer

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# Les auto-scripts de Composer sont désactivés plus haut, et ces trois
# commandes les remplacent une par une. Ce n'est pas de la coquetterie :
# `importmap:install` télécharge Turbo et Stimulus depuis un CDN, et
# `/assets/vendor/` comme `/public/assets/` sont ignorés par git. Lancées
# explicitement, un échec réseau fait échouer le build ; noyées dans un
# `composer install`, il produirait une image qui répond 200 partout sans une
# ligne de JavaScript.
RUN php bin/console cache:warmup \
 && php bin/console importmap:install \
 && php bin/console asset-map:compile

FROM base AS runtime

COPY --from=builder /app /app
COPY docker/prod/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/prod/entrypoint.sh /usr/local/bin/betclash-entrypoint

# Le Caddyfile est validé à chaque build : une faute de frappe dedans ne se
# découvre pas au démarrage sur la VM. Les clés sont factices, `validate` ne
# sert qu'à parser et provisionner — et `SERVER_NAME` porte la forme
# multi-adresses de la production, la seule qui exerce le bloc de site unique.
RUN chmod +x /usr/local/bin/betclash-entrypoint \
 && SERVER_NAME='betclash.example, localhost:80' \
    MERCURE_PUBLISHER_JWT_KEY=validation \
    MERCURE_SUBSCRIBER_JWT_KEY=validation \
    frankenphp validate --config /etc/frankenphp/Caddyfile --adapter caddyfile

ENTRYPOINT ["betclash-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
