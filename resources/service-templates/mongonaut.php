<?php

return [
    'name' => 'Mongonaut',
    'category' => 'Infrastructure',
    'description' => 'MongoDB web interface with user accounts, with a MongoDB 8 server bundled.',
    'icon' => 'mongodb',
    'kind' => 'compose',
    'port' => 8081,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/ready',
    'notes' => 'The first visit creates the admin account, so open it right after the deploy. The bundled MongoDB is only reachable from Mongonaut.',
    'env' => [
        ['key' => 'APP_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'AUTH_SECRET', 'label' => 'Auth secret', 'default' => '{random:48}', 'secret' => true],
        ['key' => 'MONGO_PASSWORD', 'label' => 'MongoDB root password', 'default' => '{random:24}', 'secret' => true],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  mongonaut:
    image: ghcr.io/withzu/mongonaut:1
    restart: unless-stopped
    depends_on: [mongo]
    environment:
      MONGO_PASSWORD: ${MONGO_PASSWORD}
      # Sets MONGO_CONNECTION_URL with the password URL-encoded, also for docker exec scripts.
      NODE_OPTIONS: "--import=data:text/javascript,process.env.MONGO_CONNECTION_URL='mongodb://root:'+encodeURIComponent(process.env.MONGO_PASSWORD)+'@mongo:27017/'"
      MONGONAUT_AUTH_SECRET: ${AUTH_SECRET}
      MONGONAUT_EXTERNAL_URL: ${APP_URL}
      MONGONAUT_TRUSTED_PROXY_HOPS: "1"
    ports:
      - "127.0.0.1:${PORT}:8081"
  mongo:
    image: mongo:8
    restart: unless-stopped
    environment:
      MONGO_INITDB_ROOT_USERNAME: root
      MONGO_INITDB_ROOT_PASSWORD: ${MONGO_PASSWORD}
    volumes:
      - db:/data/db
volumes:
  db:
YAML,
    ],
];
