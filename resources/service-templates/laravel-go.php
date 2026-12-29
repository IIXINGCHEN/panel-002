<?php

return [
    'name' => 'Laravel Go',
    'category' => 'Apps',
    'description' => 'Laravel for Go: builds the Vite assets and one binary, and runs migrations on boot.',
    'icon' => 'laravel',
    'kind' => 'app',
    'port' => 8000,
    'web' => true,
    'port_editable' => false,
    'health' => '/up',
    'notes' => 'It needs a Postgres database: set DATABASE_URL to one before the first deploy. Migrations run each time it starts. It only answers on the address in APP_URL, so keep that the same as its domain.',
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

FROM golang:1-bookworm AS build
COPY --from=node /usr/local/bin /usr/local/bin
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
WORKDIR /src
COPY . .
RUN if [ -f package.json ]; then (npm ci || npm install) && npm run build; fi
RUN go mod download && go build -o /out/server . && mkdir -p public resources storage

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates && rm -rf /var/lib/apt/lists/*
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
