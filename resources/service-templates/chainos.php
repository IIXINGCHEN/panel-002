<?php

return [
    'name' => 'ChainOS',
    'category' => 'Self-hosted',
    'description' => 'Lightweight workflow automation with a visual editor, an alternative to n8n.',
    'icon' => 'workflow',
    'kind' => 'compose',
    'port' => 5690,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/auth/ok',
    'notes' => 'Open it straight after deploying to create your account. Webhooks and plugin sign-in need a domain with https. Without one, open it through the tunnel.',
    'env' => [
        ['key' => 'APP_URL', 'label' => 'Public URL', 'default' => '{url}', 'hint' => 'The https address people open. Filled from the domain. Sign-in fails when it differs from the address in the browser.'],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  chainos:
    image: ghcr.io/ahm0xc/chainos:latest
    restart: unless-stopped
    # ChainOS only starts on an https address or a local one, so anything else falls back to the tunnel address.
    entrypoint:
      - /bin/sh
      - -c
      - |
        case "$$BETTER_AUTH_URL" in
          https://*) ;;
          *) export BETTER_AUTH_URL="http://127.0.0.1:${PORT}" ;;
        esac
        exec /app/start.sh
    environment:
      BETTER_AUTH_URL: ${APP_URL}
    ports:
      - "127.0.0.1:${PORT}:5690"
    volumes:
      - data:/data
volumes:
  data:
YAML,
    ],
];
