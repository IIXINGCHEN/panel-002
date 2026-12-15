<?php

$runtime = __DIR__.'/orangepost';
$files = ['Dockerfile' => file_get_contents($runtime.'/Dockerfile')];
foreach (['package.json', 'package-lock.json', 'server.mjs', 'database.mjs', 'queue.mjs', 'smtp.mjs'] as $file) {
    $files['runtime/'.$file] = file_get_contents($runtime.'/'.$file);
}

return [
    'name' => 'OrangePost',
    'category' => 'Self-hosted',
    'description' => 'Email API and dashboard. Install on your server with SMTP or deploy to Cloudflare.',
    'icon' => 'mail',
    'kind' => 'compose',
    'port' => 8787,
    'web' => true,
    'port_editable' => true,
    'health' => '/health',
    'cloudflare_url' => 'https://deploy.workers.cloudflare.com/?url=https://github.com/0xpratzyy/orangepost/tree/60ce0d9d5a2f8b56d92c9594efed2cffd8364480',
    'cloudflare_notes' => 'Run OrangePost in your Cloudflare account with D1, Queues and Email Service. Cloudflare guides you through setup. A sending domain and Workers Paid are needed to email arbitrary recipients.',
    'setup_warnings' => [
        'No published image is available for this local runtime. Installation builds pinned upstream source, needs network access and can be slow or run out of memory on a 1 to 2 GB server.',
        'Set a public HTTPS domain for tracking and unsubscribe links. Without a domain, the generated URL is local to this server and email links will not work for recipients.',
        'Inbound email, delivery feedback, gradual broadcasts and broadcasts to more than 100 recipients require Cloudflare.',
    ],
    'notes' => 'Sign in with the generated admin token. Local installs store data on this server and send through your SMTP provider. Cloudflare inbound email and delivery, bounce and complaint events are only available with the Cloudflare install. Gradual broadcasts and broadcasts to more than 100 recipients require Cloudflare delivery feedback. For smaller local broadcasts, select all-at-once delivery. Configure sender DNS with your SMTP provider. Use a public HTTPS domain for tracking and unsubscribe links.',
    'env' => [
        ['key' => 'ADMIN_TOKEN', 'label' => 'Admin token', 'default' => '{random:64}', 'secret' => true],
        ['key' => 'PUBLIC_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'SMTP_HOST', 'label' => 'SMTP host', 'required' => true],
        ['key' => 'SMTP_PORT', 'label' => 'SMTP port', 'default' => '587'],
        ['key' => 'SMTP_USER', 'label' => 'SMTP username'],
        ['key' => 'SMTP_PASSWORD', 'label' => 'SMTP password', 'secret' => true],
        ['key' => 'SMTP_SECURE', 'label' => 'SMTP implicit TLS', 'default' => 'false', 'hint' => 'Use true for port 465. Port 587 uses STARTTLS.'],
        ['key' => 'SMTP_REQUIRE_TLS', 'label' => 'Require SMTP TLS', 'default' => 'true', 'hint' => 'Keep true for remote SMTP servers.'],
    ],
    'files' => [
        ...$files,
        'compose.yaml' => <<<'YAML'
services:
  orangepost:
    build: .
    restart: unless-stopped
    init: true
    environment:
      ADMIN_TOKEN: ${ADMIN_TOKEN}
      PUBLIC_URL: ${PUBLIC_URL}
      SMTP_HOST: ${SMTP_HOST}
      SMTP_PORT: ${SMTP_PORT}
      SMTP_USER: ${SMTP_USER}
      SMTP_PASSWORD: ${SMTP_PASSWORD}
      SMTP_SECURE: ${SMTP_SECURE}
      SMTP_REQUIRE_TLS: ${SMTP_REQUIRE_TLS}
    ports:
      - "127.0.0.1:${PORT}:8787"
    volumes:
      - data:/data
volumes:
  data:
YAML,
    ],
];
