# POTVMS: one PHP 8.2 image for the web server, the background worker and the scheduler.
# Used by docker-compose.yml; run everything with:  docker compose up --build
#
# The chain profile (docker compose --profile chain up --build; docs/setup-docker.md) also builds the
# "chain-tools" stage further down: this same image plus Node, the compiled contracts and the indexer's
# packages, for the one-shot chain-setup service. BuildKit builds a stage only when a target needs it, so the
# plain command builds exactly the "app" stage, which is also the default (last) target.
FROM composer:2 AS composer

FROM php:8.2-cli-bookworm AS app

# Extensions the app needs on top of the official image (which already has mbstring, openssl,
# zlib, dom, iconv, ctype, sodium): pdo_mysql (database), gd (QR codes as PNG), pcntl (clean
# worker shutdown). mariadb-client provides mysqldump/mysql for the encrypted backups.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev \
        mariadb-client unzip git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql gd pcntl \
    && rm -rf /var/lib/apt/lists/*

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
    && { \
        echo 'upload_max_filesize = 10M'; \
        echo 'post_max_size = 12M'; \
        echo 'memory_limit = 512M'; \
        echo 'date.timezone = Africa/Harare'; \
    } > "$PHP_INI_DIR/conf.d/potvms.ini"

COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dependencies first so they stay cached while the code changes.
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --optimize \
    && sed -i 's/\r$//' docker/entrypoint.sh \
    && chmod +x docker/entrypoint.sh \
    && mkdir -p storage/backups storage/cache storage/certificates storage/documents storage/logs storage/sessions \
        /var/lib/potvms \
    && chown -R www-data:www-data /app /var/lib/potvms

USER www-data

# The settings file (with APP_KEY and HASH_PEPPER) lives in a volume, never in the image.
ENV POTVMS_ENV_FILE=/var/lib/potvms/env.php \
    PHP_CLI_SERVER_WORKERS=4

EXPOSE 8000

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["web"]

# ------------------------------------------------------------------ chain profile only
# Node packages for chain-setup: Hardhat with the compiled contracts (deploy + seed), and the indexer (one pass).
# Built under /app so Hardhat's compile cache, which records absolute paths, stays valid in chain-tools and the
# deploy never has to download a compiler at run time.
FROM node:24-bookworm-slim AS chain-node
WORKDIR /app
COPY contracts/package.json contracts/package-lock.json contracts/
RUN cd contracts && npm ci --no-audit --no-fund
COPY contracts/ contracts/
RUN cd contracts && HARDHAT_DISABLE_TELEMETRY_PROMPT=true npx hardhat compile
COPY indexer/package.json indexer/package-lock.json indexer/
RUN cd indexer && npm ci --omit=dev --no-audit --no-fund

# The app image plus Node (the same Debian release, so the binary's libraries are there) and those packages.
FROM app AS chain-tools
COPY --from=chain-node /usr/local/bin/node /usr/local/bin/node
COPY --from=chain-node --chown=www-data:www-data /app/contracts /app/contracts
COPY --from=chain-node --chown=www-data:www-data /app/indexer/node_modules /app/indexer/node_modules
RUN node --version
ENV HOME=/tmp \
    HARDHAT_DISABLE_TELEMETRY_PROMPT=true
CMD ["chain-setup"]

# ------------------------------------------------------------------ default target: the plain image above
FROM app
