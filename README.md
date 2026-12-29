<h1 align="center">
  <a href="https://serveros.com"><img alt="ServerOS panel: one place to run your servers" src=".github/assets/banner.webp" width="100%"></a>
</h1>

<p align="center">
  <a href="https://serveros.com">Website</a> ·
  <a href="https://serveros.com/demo">Live demo</a> ·
  <a href="https://docs.serveros.com">Docs</a> ·
  <a href="https://serveros.com/roadmap">Roadmap</a> ·
  <a href="https://discord.gg/serveros">Discord</a>
</p>

<p align="center">
  <a href="LICENSE"><img alt="License: AGPL-3.0" src="https://img.shields.io/github/license/serveroshq/panel?style=flat-square&labelColor=090915&color=4c5ee6"></a>
  <a href="https://github.com/serveroshq/panel/actions/workflows/ci.yml"><img alt="CI" src="https://img.shields.io/github/actions/workflow/status/serveroshq/panel/ci.yml?branch=main&style=flat-square&labelColor=090915&label=CI"></a>
  <a href="https://github.com/serveroshq/panel/releases/latest"><img alt="Latest release" src="https://img.shields.io/github/v/release/serveroshq/panel?style=flat-square&labelColor=090915&color=4c5ee6&label=release"></a>
  <a href="https://github.com/serveroshq/panel/pkgs/container/panel"><img alt="Downloads" src="https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2Fserveroshq%2Fpanel%2Frefs%2Fheads%2Fbadges%2Fdownloads.json&style=flat-square&labelColor=090915&color=4c5ee6"></a>
  <a href="https://discord.gg/serveros"><img alt="Discord" src="https://img.shields.io/badge/Discord-join%20us-4c5ee6?style=flat-square&labelColor=090915&logo=discord&logoColor=white"></a>
</p>

ServerOS runs the Linux servers you already own from one place. Connect a VPS from any provider with one command, then deploy apps, sites and databases, watch them, back them up and fix them, without living in a terminal. Your servers stay with your provider, on your account.

<p align="center">
  <a href="https://serveros.com/demo">
    <picture>
      <source media="(prefers-color-scheme: light)" srcset=".github/assets/dashboard-light.png">
      <img alt="The ServerOS dashboard: six machines with their load, services, updates and backups, and one critical update that needs attention" src=".github/assets/dashboard.png" width="100%">
    </picture>
  </a>
</p>

## Get started

You need a Linux server with 4 GB of memory, and ports 80, 443 and 8443 open. Run this on it:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash
```

It asks for a domain and your email, installs Docker if it's missing, and prints a setup code. Open the address it gives you, enter the code, and make your account. No domain yet? Press Enter when it asks, and the panel answers on a name made from the server's IP address.

Then go to Machines › Connect machine to add your servers. [Self-hosting](#self-hosting) has the details.

Rather not run it yourself? [serveros.com](https://serveros.com) is this same panel, hosted for you. Your first server is free.

> [!TIP]
> **No server yet?** Get your first VPS free for a month on [Synteq](https://serveros.com/synteq/go?from=github), then connect it to ServerOS with one command.

## What you can do with it

- **Machines**: connect a server with one command and see its CPU, memory and disk. What's already running on it shows up by itself, and nothing is restarted.
- **Updates**: see which packages have updates waiting and which CVEs they fix, then install them.
- **Deploys**: from Git, a Docker image or one of more than 450 templates, with domains and HTTPS.
- **Backups**: on a schedule, to S3 or another of your servers, and restored from the panel.
- **Monitoring**: uptime checks, alerts, status pages, and every service's logs in one place.
- **Workflows**: run steps on a schedule, on a push or by hand, like deploy, check and promote.
- **Teams**: members, roles, single sign-on, two-factor sign-in and an activity log.
- **AI and the API**: an MCP server for Claude, ChatGPT and Cursor, and an API for your own tools.

Coming from Coolify or Dokploy? ServerOS can import your apps.

## How it fits together

This repo is the panel, the web app you and your team work in. Each server runs [serverosd](https://github.com/serveroshq/daemon), a small open source daemon written in Rust. It connects out to your panel, so there are no extra ports to open on the servers you add.

## Self-hosting

To use your own domain, add an A record for a name like `panel.example.com` pointing at the server before you install. To move to one later, run `serveros-panel domain panel.example.com`.

You can answer the installer's questions up front:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash -s -- --domain=panel.example.com --email=you@example.com
```

It runs the official image, `ghcr.io/serveroshq/panel`. If you lose the setup code, `serveros-panel setup-code` shows it again. When there's a new release, the panel tells you.

[docs/self-hosting.md](docs/self-hosting.md) covers the rest: building the community edition yourself, installing without Docker, upgrades, backups, connecting machines, and the anonymous daily ping (and how to turn it off).

## Editions

| Edition                                     | What's in it                                                          | License                                     |
| ------------------------------------------- | --------------------------------------------------------------------- | ------------------------------------------- |
| Community, built from this repo             | The panel                                                             | [AGPL-3.0](LICENSE), free                   |
| Official image (`ghcr.io/serveroshq/panel`) | The panel plus `serveroshq/panel-ee`, off until you add a license key | AGPL-3.0, and panel-ee under its own terms  |
| [serveros.com](https://serveros.com)        | The panel, hosted for you                                             | First server free, then $3 a month for each |

Without a key, the official image works exactly like the community edition. Single sign-on, SCIM and custom roles are free in both. A ServerOS license, from £199 a year, gets your team priority support and a private Slack channel with us, and turns on your own domains, your own log storage and one status page for all your machines, with nothing to reinstall. [LICENSING.md](.github/LICENSING.md) explains what that means for you. The daemon is [AGPL-3.0](https://github.com/serveroshq/daemon/blob/main/LICENSE) too.

Companies making more than $500,000 a year that build ServerOS into their product, resell it or put their own brand on it: please read [Commercial use](.github/LICENSING.md#commercial-use). Smaller companies can get a commercial license free through our [startup programme](.github/LICENSING.md#startup-programme).

## Development

You need PHP 8.4, Composer, Node 22 and npm. SQLite works out of the box.

```sh
composer setup   # install, .env, key, migrate, build
composer dev     # the panel, queue worker, logs and Vite together
```

Set these in `.env` and open `http://serveros.localhost:8000`:

```dotenv
APP_URL=http://serveros.localhost:8000
APP_DOMAIN=serveros.localhost
SESSION_DOMAIN=.serveros.localhost
```

[CONTRIBUTING.md](.github/CONTRIBUTING.md) has the full setup, the tests and checks CI runs, and how pull requests are reviewed. On Linux, [docker/dev](docker/dev/README.md) runs it all in Docker.

## Contributing

<a href="https://serveros.com/contributors"><img alt="Ten small pixel robots" src=".github/assets/robots.svg" width="100%"></a>

Fixes, templates, translations and docs are all welcome. Read [CONTRIBUTING.md](.github/CONTRIBUTING.md) first, and look through the [good first issues](https://github.com/serveroshq/panel/labels/good%20first%20issue) if you'd like a place to start. Once your first pull request is merged, you get your own card on our [contributors page](https://serveros.com/contributors).

First-time contributors sign the [CLA](.github/CLA.md) with a comment on their pull request, and everyone follows the [Code of Conduct](.github/CODE_OF_CONDUCT.md).

## Help

- Questions and ideas: [Discussions](https://github.com/serveroshq/panel/discussions)
- Chat: [Discord](https://discord.gg/serveros)
- Bugs: [Issues](https://github.com/serveroshq/panel/issues/new/choose)
- Security problems: please don't open an issue, follow [SECURITY.md](.github/SECURITY.md)

## Star history

<a href="https://www.star-history.com/#serveroshq/panel&type=date&legend=top-left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/chart?repos=serveroshq/panel&type=date&legend=top-left&theme=dark">
    <img alt="Stars on serveroshq/panel over time" src="https://api.star-history.com/chart?repos=serveroshq/panel&type=date&legend=top-left" width="100%">
  </picture>
</a>

## License

The panel is licensed under the [GNU Affero General Public License v3.0](LICENSE). Copyright © 2026 ServerOS Cloud Ltd.

The ServerOS name and logo are trademarks of ServerOS Cloud Ltd and aren't covered by the AGPL. See [TRADEMARKS.md](.github/TRADEMARKS.md).
