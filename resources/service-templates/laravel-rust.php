<?php

return [
    'name' => 'Laravel Rust',
    'category' => 'Apps',
    'description' => 'Laravel for Rust: builds the release binary and the Vite assets, and runs migrations on boot.',
    'icon' => 'laravel',
    'kind' => 'app',
    'port' => 8000,
    'web' => true,
    'port_editable' => false,
    'health' => '/up',
    'health_retries' => 30,
    'notes' => 'It needs a Postgres database: set DATABASE_URL to one before the first deploy. Migrations run each time it starts. It only answers on the address in APP_URL, so keep that the same as its domain. The first build compiles every crate, so give it a few minutes.',
    'dockerfile' => '.serveros/Dockerfile',
    'env' => [
        ['key' => 'APP_KEY', 'label' => 'App key', 'default' => '{base64:32}', 'secret' => true, 'hint' => 'Generated. Keep it the same between deploys.'],
        ['key' => 'APP_ENV', 'label' => 'Environment', 'default' => 'production'],
        ['key' => 'APP_DEBUG', 'label' => 'Debug mode', 'default' => 'false'],
        ['key' => 'APP_URL', 'label' => 'App URL', 'default' => '{url}'],
        ['key' => 'DATABASE_URL', 'label' => 'Database URL', 'default' => '', 'secret' => true, 'hint' => 'A Postgres service, like postgres://user:password@host:5432/database.'],
        ['key' => 'LOG_CHANNEL', 'label' => 'Logs', 'default' => 'stderr', 'hint' => 'stderr puts Laravel’s errors in the container’s output, where ServerOS’s Logs page (and Ask AI) can read them.'],
    ],
    'files' => [
        '.serveros/Dockerfile' => <<<'DOCKERFILE'
FROM node:24-bookworm-slim AS node

FROM rust:1-slim-bookworm AS build
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates git pkg-config libssl-dev && rm -rf /var/lib/apt/lists/*
COPY --from=node /usr/local/bin /usr/local/bin
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
WORKDIR /src
COPY . .
# The app's own .cargo/config.toml keeps build files in a shared local folder. Keep them in target here.
ENV CARGO_BUILD_BUILD_DIR=/src/target
RUN cargo build --release --locked || cargo build --release
RUN if [ -f package.json ]; then (npm ci || npm install) && npm run build; fi
RUN mkdir -p /out public resources storage \
    && cp "$(find target/release -maxdepth 1 -type f -perm -u+x ! -name '*.so' ! -name 'build-script-*' | head -n1)" /out/server

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates libssl3 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY --from=build /out/server ./server
COPY --from=build /src/public ./public
COPY --from=build /src/resources ./resources
COPY --from=build /src/storage ./storage
ENV APP_BASE_PATH=/app SERVER_HOST=0.0.0.0 SERVER_PORT=8000
EXPOSE 8000
CMD ["sh", "-c", "if [ -n \"$DATABASE_URL\" ]; then ./server migrate --force || exit 1; fi; exec ./server"]
DOCKERFILE,
    ],
];
