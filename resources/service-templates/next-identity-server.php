<?php

return [
    'name' => 'Next-Identity Server',
    'category' => 'Infrastructure',
    'description' => 'Your own sign-in server: OpenID Connect and OAuth 2.0 for your apps, with two-factor and single sign-on.',
    'icon' => 'shield',
    'kind' => 'compose',
    'port' => 3000,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/ready',
    'notes' => 'Add a domain: it only starts on HTTPS, and it sends its emails over SMTP. Sign up at /signup, then make yourself an admin in the database with update users set role = \'admin\' where email = \'you@example.com\'; and sign in again. Its rate limits see every visitor as the machine\'s proxy, so everyone shares them. It runs with Postgres.',
    'env' => [
        ['key' => 'APP_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'TRUSTED_ORIGINS', 'label' => 'Trusted app origins', 'default' => '', 'hint' => 'Optional. Your apps\' HTTPS addresses, comma-separated, like https://app.example.com'],
        ['key' => 'EMAIL_FROM', 'label' => 'Email from', 'default' => '', 'required' => true, 'hint' => 'Like Auth <no-reply@example.com>'],
        ['key' => 'SMTP_HOST', 'label' => 'SMTP host', 'default' => '', 'required' => true],
        ['key' => 'SMTP_PORT', 'label' => 'SMTP port', 'default' => '587', 'hint' => 'Port 465 uses TLS from the start. Any other port must offer STARTTLS.'],
        ['key' => 'SMTP_USER', 'label' => 'SMTP username', 'default' => '', 'required' => true],
        ['key' => 'SMTP_PASSWORD', 'label' => 'SMTP password', 'default' => '', 'secret' => true, 'required' => true],
        ['key' => 'AUTH_SECRET', 'label' => 'Auth secret', 'default' => '{random:48}', 'secret' => true],
        ['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => '{random:24}', 'secret' => true],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  auth-server:
    image: ghcr.io/sajanv88/auth-server:v1.10.0
    restart: unless-stopped
    depends_on: [db]
    command: ["sh", "-c", "node packages/db/dist/migrate.mjs && exec node apps/auth-server/server.js"]
    environment:
      DATABASE_URL: postgres://auth@db:5432/auth
      PGPASSWORD: ${DB_PASSWORD}
      BETTER_AUTH_SECRET: ${AUTH_SECRET}
      BETTER_AUTH_URL: ${APP_URL}
      TRUSTED_ORIGINS: ${TRUSTED_ORIGINS}
      EMAIL_PROVIDER: smtp
      EMAIL_FROM: ${EMAIL_FROM}
      SMTP_HOST: ${SMTP_HOST}
      SMTP_PORT: ${SMTP_PORT}
      SMTP_USER: ${SMTP_USER}
      SMTP_PASSWORD: ${SMTP_PASSWORD}
    ports:
      - "127.0.0.1:${PORT}:3000"
  db:
    image: postgres:17
    restart: unless-stopped
    environment:
      POSTGRES_DB: auth
      POSTGRES_USER: auth
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    volumes:
      - db:/var/lib/postgresql/data
volumes:
  db:
YAML,
    ],
];
