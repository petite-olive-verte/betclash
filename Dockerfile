#syntax=docker/dockerfile:1
# FrankenDeploy - Dockerfile for betclash
# Based on official Symfony Docker best practices

###################
# Versions
###################
FROM dunglas/frankenphp:1.12.7-php8.3 AS frankenphp_upstream

###################
# Base Stage
###################
FROM frankenphp_upstream AS frankenphp_base

WORKDIR /app

# Install system dependencies (netcat-openbsd is used by docker-entrypoint for
# the database wait loop)
RUN apt-get update && apt-get install -y --no-install-recommends \
    acl \
    file \
    gettext \
    git \
    netcat-openbsd \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN set -eux; \
    install-php-extensions \
        ctype \
        iconv \
        intl \
        opcache \
        zip \
        pdo_pgsql \
        pcntl \
        @composer \
    ;

# SECURITY: Create non-root user for running the application
ARG UID=1000
ARG GID=1000
RUN groupadd --gid ${GID} app && \
    useradd --uid ${UID} --gid ${GID} --create-home --shell /bin/bash app && \
    mkdir -p /app/var /data /config && \
    chown -R app:app /app /data /config

# Copy entrypoint script
COPY --link --chmod=755 docker-entrypoint.sh /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
# App-level health probe: proves the application answers, not just that the
# Caddy process is up
HEALTHCHECK --start-period=60s CMD curl -f http://localhost:8080/health || exit 1
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]

###################
# Development Stage
###################
FROM frankenphp_base AS frankenphp_dev

ENV APP_ENV=dev
ENV XDEBUG_MODE=off

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Copy source and install dependencies
COPY --link . ./
RUN set -eux; \
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-scripts --no-progress --prefer-dist; \
    # Build Symfony assets (Sass, AssetMapper)
    if php bin/console list 2>/dev/null | grep -q "sass:build"; then \
        php bin/console sass:build; \
    fi; \
    if php bin/console list 2>/dev/null | grep -q "importmap:install"; then \
        php bin/console importmap:install; \
    fi; \
    # Store built assets for volume mount
    mkdir -p /app-assets && cp -r public/assets var/sass /app-assets/ 2>/dev/null || true

# SECURITY: Run as non-root user
USER app

# Note: source code is mounted as volume in dev mode
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--watch"]

###################
# Production Stage
###################
FROM frankenphp_base AS frankenphp_prod

ENV APP_ENV=prod
ENV APP_DEBUG=0

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Production PHP settings: OPcache tuned for immutable containers
# (timestamps never revalidated: the code cannot change without a redeploy)
COPY <<EOF $PHP_INI_DIR/conf.d/app.prod.ini
opcache.validate_timestamps = 0
opcache.memory_consumption = 256
opcache.max_accelerated_files = 20000
opcache.interned_strings_buffer = 16
realpath_cache_size = 4096K
realpath_cache_ttl = 600
opcache.preload = /app/config/preload.php
EOF

# Copy composer files first for better caching
COPY --link --chown=1000:1000 composer.* symfony.* ./

# Install dependencies (no dev)
RUN set -eux; \
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

# Copy application source (chown at copy time: a separate chown -R layer
# would duplicate every file and double the image size)
COPY --link --chown=1000:1000 . ./

# Generate autoloader (required before running any Symfony commands)
RUN COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --classmap-authoritative --no-dev

# Build assets
# AssetMapper: install importmap dependencies and compile assets
RUN set -eux; \
    php bin/console importmap:install --no-interaction; \
    php bin/console asset-map:compile --no-interaction

# Finalize build: a failing script or warmup MUST fail the image build —
# masking it only moves the explosion to the first HTTP request in production
# Note: We don't use "composer dump-env prod" because env vars are provided at runtime
# via mounted .env.local or Docker environment variables
RUN set -eux; \
    mkdir -p var/cache var/log; \
    if COMPOSER_ALLOW_SUPERUSER=1 composer run-script --list --no-dev | grep -q post-install-cmd; then \
        COMPOSER_ALLOW_SUPERUSER=1 composer run-script --no-dev post-install-cmd; \
    fi; \
    php bin/console cache:clear --no-interaction; \
    php bin/console cache:warmup --no-interaction; \
    chmod +x bin/console; \
    chown -R app:app var; \
    sync

# BetClash : le hub Mercure est servi par le Caddy de FrankenPHP, sur la même
# origine que l'application (ADR-009). On reprend le Caddyfile de production à
# bloc de site unique ; derrière le Caddy frontal de FrankenDeploy, SERVER_NAME
# vaut « :8080 », une seule adresse, donc un seul hub. Le Caddyfile est validé
# au build : une faute de frappe ne se découvre pas au déploiement. La
# validation tourne en root et crée /data/caddy, où le hub ouvre sa base : on
# rend /data et /config à `app`, sinon le hub refuse de démarrer.
COPY --link docker/prod/Caddyfile /etc/caddy/Caddyfile
RUN SERVER_NAME=:8080 \
    MERCURE_PUBLISHER_JWT_KEY=validation \
    MERCURE_SUBSCRIBER_JWT_KEY=validation \
    frankenphp validate --config /etc/caddy/Caddyfile --adapter caddyfile \
 && chown -R app:app /data /config

# SECURITY: Run as non-root user
USER app
