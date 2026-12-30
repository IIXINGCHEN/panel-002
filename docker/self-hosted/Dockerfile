# syntax=docker/dockerfile:1
#
# The ServerOS panel, for running on your own server (self-hosted). One
# image runs every part: the web server (FrankenPHP, which is Caddy with
# PHP built in, so HTTPS certificates come on their own), the queue
# worker, the scheduler and the gateway the daemons connect to. Which one
# a container is comes from its command (see entrypoint.sh); compose.yaml
# runs one of each, with PostgreSQL 16 and Redis.
#
# Built from the repository's root:
#
#   docker build -f docker/self-hosted/Dockerfile -t serveros/panel .
#
# From the public repository (serveroshq/panel) this is the community
# edition: AGPL-3.0 only, no paid code. The official image
# (ghcr.io/serveroshq/panel) is built by ServerOS from a checkout that
# also requires the commercial panel-ee package, which needs a Composer
# auth JSON that can read it: --secret id=composer_auth,env=COMPOSER_AUTH.
# The packages named in REMOVE_PACKAGES are left out (serveroshq/serveros.com,
# the parts only serveros.com runs); any other stays in. See
# docs/self-hosting.md.
#
# Every image below is pinned to the digest its tag pointed to, so a tag
# that's moved upstream can't change what gets built. Dependabot raises a
# pull request when a tag moves (.github/dependabot.yml).

FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM node:22-bookworm-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e AS node

# The gateway (serveros-gateway) from the daemon's public repository, at
# the release tag the panel is tested with, which must still be the commit
# in DAEMON_COMMIT (a tag can be moved; bump both together).
FROM rust:1-bookworm@sha256:e8e9a26557403bec5a37ba8b0c3f57ec0992f984ade7dee820071ab418a86b85 AS gateway
ARG DAEMON_REF=v0.1.1-pre.67
ARG DAEMON_COMMIT=78823f0c8e809c68dd230ec07df03429a6ada043
RUN git clone --depth 1 --branch "${DAEMON_REF}" https://github.com/serveroshq/daemon.git /src \
    && { [ -z "${DAEMON_COMMIT}" ] || [ "$(git -C /src rev-parse HEAD)" = "${DAEMON_COMMIT}" ]; }
WORKDIR /src
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    cargo build --release --locked -p serveros-gateway \
    && cp target/release/serveros-gateway /usr/local/bin/serveros-gateway

# The classic dashboard, for people who chose it in Settings › Appearance: a
# finished build that doesn't change (CLASSIC.md on the classic-dashboard
# branch). It goes on 31 March 2027.
FROM composer AS classic
ARG CLASSIC_COMMIT=e381f6ae8dda85f80e371b2801786425eae595e4
RUN git init -q /classic \
    && git -C /classic fetch -q --depth 1 https://github.com/serveroshq/panel.git "${CLASSIC_COMMIT}" \
    && git -C /classic checkout -q FETCH_HEAD \
    && test -f /classic/build-classic/manifest.json

# PHP with the extensions the panel uses. phpredis is pinned so a new
# release can't break the build: for hours after 6.4.0 came out, PECL
# still named 6.3.0 as stable and install-php-extensions gave 6.4.0 the
# wrong options (#313).
FROM dunglas/frankenphp:1-php8.4-bookworm@sha256:21ea814d9cbe65d779bc3f5275af30a5bee498e26fa0b40541189ca249cadab0 AS php
RUN install-php-extensions bcmath exif gd intl opcache pcntl pdo_pgsql redis-6.3.0 sockets zip \
    && apt-get update \
    && apt-get install -y --no-install-recommends git openssh-client ca-certificates curl libcap2-bin tini \
    && rm -rf /var/lib/apt/lists/*

# Composer and Node build the app: vendor/ and public/build.
FROM php AS build
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
WORKDIR /app

# The packages first, so code changes don't install them again. The
# serveros.com package is removed from the lock (only its entry: every
# other package stays on its locked version).
ARG REMOVE_PACKAGES="serveroshq/serveros.com"
COPY composer.json composer.lock ./
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    --mount=type=cache,target=/root/.composer/cache \
    for package in ${REMOVE_PACKAGES}; do \
        if grep -q "\"${package}\"" composer.json; then \
            composer remove "${package}" --no-update --no-scripts; \
        fi; \
    done \
    && composer update ${REMOVE_PACKAGES} --no-dev --no-scripts --no-autoloader --no-install --prefer-dist \
    && composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY package.json package-lock.json .npmrc ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit --no-fund

COPY . .
# Never a developer's .env, build or caches from the context, nor what a
# local build copied into public/ from a package (each folder's .gitignore
# from vite.config.ts lists them), like serveros.com's install.sh and
# robots.txt: without them, /install.sh is the panel's own, pointing at
# this install (DaemonInstallScriptController), and /robots.txt the
# panel's. The route helpers are written for serveros.com's domain, so
# links to the docs go to docs.serveros.com; workspace links are paths,
# whatever the domain.
RUN rm -rf .env public/build public/hot bootstrap/cache/*.php \
    && for ignore in $(grep -rlx --include=.gitignore '# From a private package: vite.config.ts copies these in.' public); do \
        [ -f "$ignore" ] || continue; \
        dir=$(dirname "$ignore"); \
        if grep -qx '\*' "$ignore"; then rm -rf "$dir"; \
        else sed -n 's#^/##p' "$ignore" | while read -r file; do rm -rf "${dir:?}/$file"; done; fi; \
    done \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover --ansi \
    && APP_URL=https://serveros.com APP_DOMAIN=serveros.com npm run build \
    && rm -rf node_modules tests storage/logs/* storage/framework/views/*

# What runs.
FROM php AS panel
ARG SERVEROS_VERSION=dev
COPY --from=gateway /usr/local/bin/serveros-gateway /usr/local/bin/serveros-gateway
COPY --from=build /app /app
COPY --from=classic /classic/build-classic /app/public/build-classic
COPY docker/self-hosted/Caddyfile /etc/caddy/Caddyfile
COPY docker/self-hosted/php.ini /usr/local/etc/php/conf.d/zz-serveros.ini
COPY docker/self-hosted/entrypoint.sh /usr/local/bin/serveros-entrypoint

# Everything runs as one unprivileged user; the web server may still bind
# ports 80 and 443. The app's .env points into storage (a volume), where
# the web installer saves what it's given (email, for one); compose.yaml's
# own settings still come first.
# public/storage (uploaded icons) is made here too: the app can't write to
# public/, and a link made inside a container is gone after an update.
RUN useradd --uid 1000 --user-group --home-dir /app --no-create-home serveros \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && mkdir -p /app/storage/app/private /app/storage/app/public /app/storage/framework/cache \
        /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs \
        /app/bootstrap/cache /data/caddy /config/caddy /gateway \
    && chown -R serveros:serveros /app/storage /app/bootstrap/cache /data /config /gateway \
    && chmod +x /usr/local/bin/serveros-entrypoint \
    && echo "${SERVEROS_VERSION}" > /app/VERSION \
    && ln -s storage/app/private/settings.env /app/.env \
    && ln -s /app/storage/app/public /app/public/storage

USER serveros
WORKDIR /app
ENV SERVEROS_EDITION=self-hosted \
    SERVEROS_DOCKER=true \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

EXPOSE 80 443 443/udp 8443
# FrankenPHP's own check asks Caddy, which only the web container runs:
# compose.yaml checks that one itself.
HEALTHCHECK NONE
ENTRYPOINT ["serveros-entrypoint"]
CMD ["web"]
