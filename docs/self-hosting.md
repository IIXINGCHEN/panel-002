# Self-hosting ServerOS

You can run the ServerOS panel on your own server, with Docker. It's the same panel as serveros.com, without the billing: every workspace on your install is active, with no plan, trial or card. You pay for the server; ServerOS costs nothing.

## Editions

|                                                 | What's in it                                                                                  | License                                                                                                                  |
| ----------------------------------------------- | --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| The official image (`ghcr.io/serveroshq/panel`) | The open source panel, plus the paid features in the commercial `serveroshq/panel-ee` package | The panel is AGPL-3.0; panel-ee is under its own commercial license and runs as the free edition until you add a license |
| Built from source (`serveroshq/panel`)          | The community edition: the open source panel only, with no paid code                          | AGPL-3.0                                                                                                                 |

The install script uses the official image. Without a license key it works exactly like the community edition: the same features and limits. Single sign-on, SCIM and custom roles are free. The paid features (your own domains, your own log storage and one status page for all your machines) turn on when you paste a key in Settings › License. There's nothing to reinstall or download.

Built from source, Settings › License says it's the community edition and how to switch: set `SERVEROS_IMAGE=ghcr.io/serveroshq/panel:latest` in `/opt/serveros/.env` (or run the install script again with `--image=ghcr.io/serveroshq/panel`), then `serveros-panel upgrade` (it backs up first, and brings `compose.yaml` up to date; `docker compose pull && docker compose up -d` in `/opt/serveros` only changes the image). Your data stays. Then paste the key in the same place.

## What you need

- A Linux server you can reach from the internet, with 2 CPUs, 4 GB of memory and 20 GB of disk to start with. Any distribution Docker runs on is fine.
- A domain for the panel, like `panel.example.com`, and access to its DNS.
- Ports 80 and 443 open (the panel, with free Let's Encrypt certificates) and 8443 (where your machines connect).

On a home network with no public domain, see [On a home network without a domain](#on-a-home-network-without-a-domain) instead.

The panel answers on the domain, and each workspace at a path on it (`panel.example.com/acme`). So before you install, add one DNS record pointing at the server:

| Type | Name                | Value                |
| ---- | ------------------- | -------------------- |
| A    | `panel.example.com` | the server's address |

(Add an AAAA record too if the server has IPv6.) That one record is all it needs: there's no wildcard record to add. The certificate is made the first time someone visits, so there's nothing to set up for it.

Is the domain on Cloudflare? Set the record to DNS only (grey cloud). Machines connect to the same name on port 8443 with their own certificates, which Cloudflare's proxy can't pass on. To keep the panel itself behind Cloudflare, see [Behind a Cloudflare Tunnel](#behind-a-cloudflare-tunnel).

No domain yet? Install without one (below) and the panel answers on a name made from the server's IP address, like `203-0-113-10.sslip.io`, until you [give it your own](#without-a-domain). To open workspaces on a different name, see [Workspace addresses](#workspace-addresses).

## Installing

Installing has two parts: putting ServerOS on the server, then setting it up in your browser with the web installer. Until it's set up, every page of the panel opens the installer, and the installer asks first for a **setup code**: a one-time code only someone who can get into the server can see. Once you finish, the installer is gone for good and the code stops working.

### With your AI app

ServerOS has an MCP server for installing it, at `https://serveros.com/mcp`, with no account. Add it to Claude Code (or any app that takes a remote MCP server):

```sh
claude mcp add --transport http serveros https://serveros.com/mcp
```

Then ask: "Install ServerOS on my server." It asks where (a server you reach over SSH, the server you're on, or this computer to try it), the domain and an email, checks the server, your DNS and your firewall from the internet, shows you the install command before it runs it, and checks the panel answers afterwards. Your AI app runs the commands over your own SSH access; passwords and tokens never go through the chat.

### With Docker (recommended)

On the server:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash
```

That runs the official image. It asks for the panel's domain and your email; to give them up front, end the command with `sudo bash -s -- --domain=panel.example.com --email=you@example.com`. To read the script first, it's [docker/self-hosted/install.sh](../docker/self-hosted/install.sh); it does the same from a checkout (`sudo bash docker/self-hosted/install.sh --domain=… --email=…`).

To run the community edition instead, build it on the server (see [Building the community edition yourself](#building-the-community-edition-yourself)) and point the script at it with `--image` and `--version` (any name and tag you built it as):

```sh
git clone https://github.com/serveroshq/panel.git && cd panel
docker build -f docker/self-hosted/Dockerfile -t serveros/panel:dev .
sudo bash docker/self-hosted/install.sh --domain=panel.example.com --email=you@example.com --image=serveros/panel --version=dev
```

#### Without a domain

Press Enter when the script asks for the domain, or give it the server's IP address (`--domain=203.0.113.10`). Run where nobody can be asked, like a server template's first boot, it does the same by itself and needs no email. The panel then answers on a name made from the server's address, like `https://203-0-113-10.sslip.io`. [sslip.io](https://sslip.io) is a free service that points such a name at the address in it, so there's no DNS to set up. The certificate still comes from Let's Encrypt, which limits how many it gives out for sslip.io names each week across everyone who uses them, so now and then it takes a while to arrive.

When you have a domain, add an A record for it pointing at the server, then run:

```sh
serveros-panel domain panel.example.com you@example.com
```

It restarts the panel on the new name and makes the gateway a certificate for it. Everyone signs in again at the new address. Do it before you connect machines if you can: a machine connected on the old name may need connecting again from Machines › Connect machine.

To see whether a server is ready first, without changing anything: `curl -fsSL https://serveros.com/panel.sh | bash -s -- --check`. It prints the system, memory, disk, Docker, which of ports 80, 443 and 8443 are taken, and the server's public address.

The script installs Docker if it isn't there, writes the settings to `/opt/serveros/.env` (with new keys and passwords), starts ServerOS and waits for it to answer. It takes a few minutes the first time. Its last lines show the setup code.

Then open `https://panel.example.com`, enter the code, and go through the steps:

1. **Server check.** Docker has everything, so it's all green.
2. **Database.** The install brings its own PostgreSQL, already set up, so this one is done for you.
3. **Address.** Set by the install (`--domain`). The installer checks that it points at the server.
4. **Email.** Your SMTP server, with a test email before it's saved. You can skip it and come back to it later in `/opt/serveros/.env` (see [Email](#email)).
5. **Your account and first workspace.** You're the owner of the install. Your account doesn't need its email checked, so you can sign in before email is set up.
6. **Finish.** You land in your workspace, on a short welcome: what you run, what your machines collect, and the command to connect your first one. There's no plan step.

#### Setting it up from a script

A server template, or anything else that installs ServerOS with nobody at a browser, can do the web installer's part with one command once the install script has finished:

```sh
printf '%s' "$PASSWORD" | serveros-panel artisan install:owner --email=you@example.com --name="Your Name"
```

It makes the owner's account and their first workspace (named after them, or `--workspace="Acme"`), and the install is set up: the address sends people to sign in, not to the installer. Email stays as `.env` has it, so set it up there (see [Email](#email)) or later.

The password is read from standard input, so it never shows in the process list. One line ending at its end is dropped, so `echo` works too. It's held to the same rules as the panel's own forms: 12 to 128 characters, with upper and lower case letters, a number and a symbol, and not one found in a known data leak.

What it exits with tells a script what happened:

| Exit | Meaning                                                                                |
| ---- | -------------------------------------------------------------------------------------- |
| `0`  | The owner and workspace are made.                                                      |
| `1`  | Something else is wrong, like a missing or bad `--email` or `--name`. Nothing is made. |
| `2`  | The password was refused. The reasons are printed. Nothing is made.                    |
| `3`  | The install is set up already. Nothing changes, so running it twice is safe.           |

To change a password later, without the reset email:

```sh
printf '%s' "$PASSWORD" | serveros-panel artisan user:password you@example.com
```

Same rules, and `2` when the password is refused (`1` when no account uses that email). The account is signed out everywhere, and two-factor stays as it was. On a plain server both are `php artisan install:owner` and `php artisan user:password`.

### On a plain server

This runs the code you check out, so it's the community edition: the paid features only come with the official image, which runs with Docker.

You'll need PHP 8.4 (with the bcmath, ctype, curl, dom, fileinfo, intl, mbstring, openssl, pdo, tokenizer, xml and zip extensions, and pdo_pgsql for PostgreSQL), Composer, Node 22, a web server (nginx with PHP-FPM, or Caddy) and a database: PostgreSQL is best, MySQL, MariaDB and SQLite work too.

1. Put the code in place and build it, as root or a deploy user, not the web server's user:

    ```sh
    git clone https://github.com/serveroshq/panel.git /var/www/serveros && cd /var/www/serveros
    composer install --no-dev --optimize-autoloader
    npm ci && npm run build
    cp .env.example .env
    sed -i 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/' .env
    ```

    A checkout is the self-hosted edition unless `.env` says otherwise (`SERVEROS_EDITION=self-hosted` is the default).

2. Let PHP write `storage`, `bootstrap/cache` and `.env` (the installer saves its settings there):

    ```sh
    chown -R www-data:www-data storage bootstrap/cache .env
    ```

    That's all PHP needs to write. Leave the rest of the code owned by root or the deploy user, so the web server can't change it. Run updates as that user too, as in [Upgrading](#upgrading): `bootstrap/cache` belongs to the web server's user now, so Composer skips its scripts and `php artisan package:discover` runs as `www-data`.

3. Point the web server at `/var/www/serveros/public`, for `panel.example.com`, with HTTPS. With Caddy:

    ```
    panel.example.com {
        root * /var/www/serveros/public
        php_fastcgi unix//run/php/php8.4-fpm.sock
        file_server
    }
    ```

    (With nginx, use certbot the same way.)

4. Make an empty database and a user for it, for example on PostgreSQL:

    ```sh
    sudo -u postgres createuser --pwprompt serveros
    sudo -u postgres createdb --owner=serveros serveros
    ```

5. Keep a queue worker running (a systemd service running `php artisan queue:work --tries=3` in `/var/www/serveros`), and add the scheduler to the web server user's crontab:

    ```
    * * * * * cd /var/www/serveros && php artisan schedule:run >> /dev/null 2>&1
    ```

6. Get the setup code, as the web server's user:

    ```sh
    sudo -u www-data php artisan install:code
    ```

7. Open `https://panel.example.com`, enter the code and go through the steps. The server check says what's missing, with the fix. In the database step you pick PostgreSQL, MySQL or MariaDB, or SQLite, the installer tries the connection, saves it to `.env` and sets up the tables, with a bar as it goes. The address step saves `APP_URL` and checks it points here. Email and your account are as with Docker.

If there's no `APP_KEY` in `.env`, the installer makes one first. It only ever changes its own settings in `.env` (the database, the address and email), keeping every other line as it was, and leaves the file readable by its owner only. Run `php artisan` as the web server's user from then on.

### Behind a Cloudflare Tunnel

If you'd rather not open ports 80 and 443, the panel can sit behind a [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/). cloudflared runs next to the panel, carries its traffic from Cloudflare, and Cloudflare does HTTPS.

Machines are the exception. They connect to the gateway with their own certificates, which Cloudflare's proxy can't pass on, so the gateway needs a name of its own that points straight at the server, with port 8443 open to your machines.

1. In Cloudflare, open Networking › Tunnels and create a tunnel with Cloudflared. Copy the token from its install command (the long string after `--token`).
2. Add a DNS record for the gateway, DNS only (grey cloud): an A record for `gateway.example.com` with the server's address.
3. Install with the token and the gateway's name:

    ```sh
    sudo bash docker/self-hosted/install.sh --domain=panel.example.com \
        --tunnel-token=eyJhIjoi... --gateway-host=gateway.example.com
    ```

    There's no `--email` to give: Let's Encrypt isn't used.

4. In the tunnel's Routes, add a published application for `panel.example.com` with the service URL `http://web:80`. Cloudflare adds its DNS record. Check the full hostname before you save: a route on the bare domain takes over whatever that domain serves now.

Then open `https://panel.example.com` and set it up as usual. The address step checks the tunnel and the gateway's name.

The script adds this to `/opt/serveros/.env`:

| Setting                                                | What it does                                                                            |
| ------------------------------------------------------ | --------------------------------------------------------------------------------------- |
| `SERVEROS_TUNNEL=cloudflare`                           | Plain HTTP serves the panel, and the visitor's address comes from Cloudflare's headers. |
| `CLOUDFLARE_TUNNEL_TOKEN`                              | The tunnel's token, for the `cloudflared` container.                                    |
| `COMPOSE_PROFILES=tunnel`                              | Starts the `cloudflared` container.                                                     |
| `SERVEROS_GATEWAY_HOST`                                | Where machines connect, and the name on the gateway's certificate.                      |
| `HTTP_PORT`, `HTTPS_PORT`                              | `127.0.0.1:18080` and `127.0.0.1:18443`: the panel only listens on the server itself.   |
| `CADDY_GLOBAL_OPTIONS=local_certs`, `GATEWAY_PANEL_CA` | The gateway reaches the panel inside Docker with Caddy's own certificate.               |

Three things to know:

- Settings › General shows whether the tunnel is connected, from cloudflared's ready check (`http://cloudflared:20241/ready`; `SERVEROS_TUNNEL_READY_URL` changes it).
- Workspaces open at a path on the panel's domain (`panel.example.com/acme`), so Cloudflare's free certificate covers them.
- To move an existing install behind a tunnel, run the script again with `--tunnel-token` and `--gateway-host`. Machines connected before then use the old gateway name, so connect them again from Machines › Connect machine.

### Your machines' apps behind a tunnel

A machine can serve its apps through a Cloudflare Tunnel too, so it needs no open ports for them. Open the machine's Settings, find Cloudflare Tunnel, and paste a tunnel's token (or its whole install command). ServerOS installs cloudflared on the machine from Cloudflare's package repository and runs it as the `serveros-tunnel` service, with the token kept root-only in `/etc/serveros/tunnel.env`. The panel doesn't keep the token once the machine has it.

The machine's proxy then answers each app's domain over plain HTTP, since Cloudflare does HTTPS. In the tunnel's Routes, add a published application for each app's domain, or one wildcard like `*.example.com`, with the service URL `http://localhost:80`. Deploy apps with their domain as usual. Taking the tunnel off stops cloudflared, and the apps get their own certificates again.

This needs the daemon at v0.1.1-pre.37 or later on the machine, with Caddy as its proxy (the default) or nginx.

### On the same server as your apps

After an install the panel has ports 80 and 443 to itself. An app you deploy on that server needs them too for an address, so the two share them.

The panel sets this up when you need it. Connect the server to its own panel (Machines › Connect machine), then deploy an app with an address there. The deploy dialog says that the panel is on this server too. The panel goes offline for a moment while it moves, and the deploy waits, then carries on by itself. It only happens once, and it takes an install admin's deploy to start it.

You can also run it on the server yourself:

```sh
sudo serveros-panel share-ports
```

It installs [Caddy](https://caddyserver.com) on the server and puts it in front of the panel and your apps. The panel moves to a port that only the server can reach, and its certificates move with it. If anything goes wrong, the panel goes back to how it was.

It changes these:

| What                                   | Now                                                                     |
| -------------------------------------- | ----------------------------------------------------------------------- |
| `/etc/caddy/Caddyfile`                 | Reads the panel's site and your apps' sites. ServerOS writes this file. |
| `/etc/caddy/serveros-panel.caddy`      | The panel's site.                                                       |
| `/etc/caddy/serveros.d`                | One file for each app with an address, as on any other machine.         |
| `SERVEROS_FRONT=caddy` in `.env`       | The panel is behind the server's own Caddy.                             |
| `HTTP_PORT` and `HTTPS_PORT` in `.env` | `127.0.0.1` ports, `18080` and `18443` if they're free.                 |
| ufw or firewalld, if one is on         | Ports 80 and 443 are allowed.                                           |

Good to know:

- An app can't have the panel's own address, or one the panel answers on itself, like a workspace's old one (`acme.panel.example.com`). Any other name is fine, under the panel's too.
- It isn't for a panel behind a Cloudflare Tunnel (ports 80 and 443 are free there already), one bound to a single address with `bind`, or one with ports or Caddy options of its own in `.env`.
- It won't touch an `/etc/caddy/Caddyfile` with your own sites in it.
- It needs systemd, and apt unless Caddy is installed already.

To give the ports back to the panel, run `sudo serveros-panel share-ports off`. The addresses of apps on this server stop working until you share the ports again.

### On a home network without a domain

A panel on your own network, like a homelab server on `192.168.1.20`, can't get certificates from Let's Encrypt, which checks the name from the internet. It can run on Caddy's own certificates instead:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash -s -- --local-certs
```

It needs no email. The panel still needs a name, and the script picks one of these:

- **An sslip.io name**, like `192-168-1-20.sslip.io`, made from the server's address on your network. That's what you get with no `--domain`, or with the address itself (`--domain=192.168.1.20`). [sslip.io](https://sslip.io) points the name at the address in it, with nothing to set up. Some routers turn down DNS answers with a home address in them (DNS rebinding protection): if the name doesn't resolve, allow `sslip.io` in the router's settings.
- **A name on your own DNS**, like `panel.home.arpa`, pointing at the server (in your router or Pi-hole, say). Give it with `--domain=panel.home.arpa`.

Workspaces open at a path on that name, like `https://192-168-1-20.sslip.io/acme`, so one name is all it needs.

Machines need daemon `v0.1.1-pre.43` or newer to connect to a panel like this. The connect command installs the latest, so that only matters for a machine set to stay on an older version.

Connect machines from Machines › Connect machine as usual. The command is longer: it downloads the panel's CA and stops unless it matches the SHA-256 in the command. From then on that CA is the only one trusted for your panel, by the install and by the daemon, which keeps it in `/etc/serveros/panel-ca.crt`.

Keep the `caddy-data` volume. If it's reset, Caddy makes a new CA, and machines connected before stop getting daemon updates until you connect them again.

Browsers warn about the panel's certificate until you trust its CA. Download it from `https://192-168-1-20.sslip.io/panel-ca.crt` (Firefox offers to trust it straight away) and add it to your computer's trusted certificates.

The script adds this to `/opt/serveros/.env`:

| Setting                                  | What it does                                     |
| ---------------------------------------- | ------------------------------------------------ |
| `CADDY_GLOBAL_OPTIONS=local_certs`       | Caddy makes the panel's certificates itself.     |
| `GATEWAY_PANEL_CA=/gateway/panel-ca.crt` | The gateway checks the panel against Caddy's CA. |
| `DAEMON_PANEL_CA=/gateway/panel-ca.crt`  | The install command pins that CA on machines.    |

### On a server with several IP addresses

The panel listens on every address the server has: ports 80 and 443 for the panel itself, and 8443 where your machines connect. To keep those to one address, so other programs can use the same ports on the rest, tell the panel which one.

#### Already installed

Update the panel, then bind it to the address:

```sh
sudo serveros-panel upgrade latest
sudo serveros-panel bind 203.0.113.10
```

`upgrade latest` moves the install onto the newest release, which has `bind`, even if it was pinned to an older version. Plain `upgrade` would keep a pinned one where it is.

`bind` checks that the server has the address, saves it in `/opt/serveros/.env` and restarts the panel on it. If something else already uses one of the ports on that address, the panel goes back to its old settings and says so. Point your domain's record at the address if it doesn't already.

To listen on every address again:

```sh
sudo serveros-panel bind all
```

#### A new install

Give the address to the install script with `--bind`:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash -s -- --domain=panel.example.com --email=you@example.com --bind=203.0.113.10
```

The script checks the address the same way, and only counts a program using one of the ports on that address (or on all of them) as being in the way.

#### What it saves

Both write the same lines to `/opt/serveros/.env`, so you can also set them by hand and run `docker compose up -d` in `/opt/serveros`:

```ini
SERVEROS_BIND=203.0.113.10
HTTP_PORT=203.0.113.10:80
HTTPS_PORT=203.0.113.10:443
GATEWAY_PUBLISH=203.0.113.10:8443
```

| Setting                   | What it does                                                    |
| ------------------------- | --------------------------------------------------------------- |
| `SERVEROS_BIND`           | The address, kept when you run the install script again.        |
| `HTTP_PORT`, `HTTPS_PORT` | Where the panel answers: that address only, on its usual ports. |
| `GATEWAY_PUBLISH`         | Where machines connect to the gateway: that address only.       |

An IPv6 address works too, like `serveros-panel bind 2001:db8::10`, which writes `[2001:db8::10]:80` and so on.

Behind a Cloudflare Tunnel the panel already listens on `127.0.0.1` only, so just the gateway moves: `bind` writes only `SERVEROS_BIND` and `GATEWAY_PUBLISH`, and leaves `HTTP_PORT=127.0.0.1:18080` and `HTTPS_PORT=127.0.0.1:18443` as they are.

To undo it by hand instead of with `serveros-panel bind all`, remove `SERVEROS_BIND` and `GATEWAY_PUBLISH`, and `HTTP_PORT` and `HTTPS_PORT` too unless the install is behind a tunnel, then run `docker compose up -d` in `/opt/serveros`. A tunnel install needs its two `127.0.0.1` lines: without them the panel would answer on every address.

#### When this server is also one of your machines

The steps above are for the panel. Apps you deploy on a machine with a domain are served by that machine's web server, which listens on every address too. To keep those to one address as well, pick one the panel isn't bound to, since the panel already has ports 80 and 443 on its own:

1. Update the daemon. This needs daemon 0.1.1-pre.65 or newer, and an older one won't start with the setting below. Daemons update themselves; to update now, run `sudo serverosd update`.
2. Open `/etc/serveros/daemon.toml`. It already has an `[integrations]` section: add a `proxy_address` line to it, and leave the lines already there as they are. Don't add a second `[integrations]`:

    ```toml
    [integrations]
    proxy = "caddy"
    firewall = "ufw"
    proxy_address = "203.0.113.11"
    ```

3. Restart the daemon:

    ```sh
    sudo systemctl restart serverosd
    ```

    About 30 seconds later it rewrites the sites it serves for that address and reloads the web server. If the web server won't take them, it puts them back and says why in `journalctl -u serverosd`.

It works with Caddy (the default) and nginx. Apache and Traefik listen where their own config says (`Listen` in Apache's `ports.conf`, the entry points in `traefik.toml`), so set the address there for those. A few things the daemon doesn't change:

- Sites you wrote yourself, outside ServerOS, keep their own addresses. Debian's default nginx site listens on every address (`listen 80 default_server`), so change it or remove it.
- With a Cloudflare Tunnel, change its routes from `http://localhost:80` to `http://203.0.113.11:80`.
- Reconnecting the machine with `serverosd enrol` writes a new `daemon.toml`, so add the line again afterwards.

To go back to every address, take the line out and restart the daemon.

### Getting the code again

The code is the same until you finish. To see it again:

```sh
serveros-panel setup-code                   # Docker
sudo -u www-data php artisan install:code   # a plain server, in the panel's folder
```

The web container's log shows it too, each time it starts (`serveros-panel logs web`). `--new` makes a new code, and anyone who had entered the old one has to enter the new one. Five wrong codes from one address and it waits ten minutes before trying again.

The code is kept in `storage/app/private/install`, as a hash to check against and a copy encrypted with `APP_KEY` so the commands above can show it. Whether the install is set up is kept in the database. Finishing deletes the code.

Installs set up before the web installer existed carry on as they are, and an install with accounts already counts as set up.

The panel is invite only once its first account exists: invite your team from Settings › Members, and they sign up with the email the invite went to. To let anyone who can open the panel make an account and their own workspace, as on serveros.com, set `SERVEROS_SIGN_UPS=open` in `.env`.

## What runs

Everything is in `/opt/serveros`: `compose.yaml` and `.env`. One image (`ghcr.io/serveroshq/panel`) runs every part of the panel, each in its own container:

| Container   | What it does                                                                    |
| ----------- | ------------------------------------------------------------------------------- |
| `web`       | The panel, and HTTPS for it (Caddy). Runs the database migrations as it starts. |
| `queue`     | Background work: jobs for your machines, emails, alerts.                        |
| `scheduler` | Monitors, backups, workflows, updates and the rest of what runs on a timer.     |
| `gateway`   | Where your machines' daemons connect (port 8443).                               |
| `db`        | PostgreSQL 16.                                                                  |
| `redis`     | Redis, for the cache and the queue.                                             |

The data is in Docker volumes: `serveros_database` (PostgreSQL), `serveros_storage` (uploads, and the key your machines' certificates are signed with), `serveros_redis` and `serveros_caddy-data` (the HTTPS certificates).

## Connecting machines

The panel and the daemon go together. Each server you manage runs `serverosd`, the open source ServerOS daemon ([serveroshq/daemon](https://github.com/serveroshq/daemon), AGPL-3.0), and your install runs the gateway those daemons connect to: the `gateway` container on port 8443, built from the same repository.

To connect a server, open Machines › Connect machine and run the command it gives you on that server. The command downloads the daemon from releases.serveros.com, checks it against the release's checksum and ServerOS's signature before installing it, and connects it to your panel at `panel.example.com:8443`. Each machine needs to reach that port, and your panel's domain on 443. Nothing has to be open on the machine itself: the daemon connects out.

The key the signature is checked with is `DAEMON_RELEASE_PUBKEY`, which the install script sets for you.

Every hour your panel fetches the newest daemon releases (see [What your install sends](#what-your-install-sends)) so it can offer your machines updates. The [daemon's repository](https://github.com/serveroshq/daemon) has its source, how to build it and how it updates itself.

If you build and sign your own daemon releases, three things have to match your key and your mirror:

- **The daemon.** Build it with `SERVEROS_RELEASE_PUBKEY` set to your public key. An installed daemon checks every update against the key compiled into it, not the panel's setting, and one built without a key installs no updates.
- **The panel.** Set `DAEMON_RELEASE_PUBKEY` to the same key (the join command checks that one) and `DAEMON_RELEASES_URL` to where you publish `stable/VERSION`, the binaries and their `SHA256SUMS`. Register each release's signed manifests with `serveros-panel artisan daemon:release manifest-amd64.json manifest-arm64.json` (with the files where the panel's container can read them), which is how your machines get the signatures, and set `DAEMON_RELEASE_FEED_URL` empty so the panel stops copying ServerOS's releases, which your key can't verify.
- **The address.** The join command downloads from that address as it is, but a machine's later self-updates only download from an `https://` address on your panel's own domain, or on `serveros.com` or a subdomain of it, and refuse any other (`http://`, or another host) with "is not a URL" or "is not a release host this daemon will download from" in its actions log. So publish your releases over HTTPS on your panel's domain, like `https://panel.example.com/releases/daemon`, or add your mirror's host to `allowed_hosts` under `[updates]` in `/etc/serveros/daemon.toml` on each machine (`"mirror.example.com"` for one host, `".example.com"` for a domain and its subdomains). That list replaces the default `".serveros.com"`, so keep that in it if you still want official releases. The address has to be `https://` either way.

Emptying the feed only stops new copies. Releases the panel already has stay until you remove them, and the highest version is offered whoever signed it, so on a panel that has been running, one of ServerOS's can still win over yours and your machines would refuse it. After emptying the feed and running `docker compose up -d` in `/opt/serveros`, remove the stored releases, then register yours:

```sh
# Removes every stored release, yours too.
serveros-panel artisan tinker --execute='App\Models\DaemonRelease::query()->delete();'
```

The panel signs each machine's certificate with its own key, made the first time it starts and kept in storage. **Keep backups of it**: without it, your machines can't reconnect, and have to be connected again.

## Email

Until you set up email, the panel only writes emails to its log (`serveros-panel logs queue`), so invitations, alerts and password resets don't arrive. Your owner account doesn't need one to get in. The web installer can set it up, with a test email first. Later, add your SMTP server to `/opt/serveros/.env`:

```sh
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=you@example.com
MAIL_PASSWORD=secret
MAIL_FROM_ADDRESS=serveros@example.com
MAIL_FROM_NAME=ServerOS
```

Then apply it:

```sh
cd /opt/serveros && docker compose up -d
```

Any other setting in `config/` that reads an environment variable can go in `.env` the same way.

## GitHub

Public repositories deploy without any setup. For private repositories, and to deploy when you push, your install needs a GitHub App of its own. The workspace owner sets it up once in **Settings › General › GitHub › Set up GitHub**, and every workspace on the install can use it:

1. Pick a name and whether the app belongs to your account or an organisation (the one that owns your repositories), then click **Create on GitHub**. GitHub opens with the permissions, webhook and return address filled in. Click **Create GitHub App** and you come back to the panel with the app saved.
2. Click **Connect GitHub**, install the app on your account or organisation and choose the repositories ServerOS may read. GitHub then asks you to authorize ServerOS, which confirms you manage that account.

If you'd rather make the app yourself, the same page has a step-by-step guide and a form for its App ID, Client ID, client secret, private key and webhook secret. The panel checks them with GitHub before it saves them, and keeps the secrets encrypted in its database.

The app needs Contents and Pull requests set to Read and write, Metadata read-only, Organization permissions → Members set to Read-only, the Push and Pull request events, `https://panel.example.com/github/setup` as its callback URL with **Request user authorization (OAuth) during installation** ticked, and `https://panel.example.com/api/github/webhook` as its webhook URL. GitHub has to reach that webhook URL for deploy on push.

To manage the app in `.env` instead, set `GITHUB_APP_ID`, `GITHUB_APP_SLUG`, `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_PRIVATE_KEY` (the .pem file's contents, base64 encoded) and `GITHUB_APP_WEBHOOK_SECRET`. Those win over the one saved in Settings.

## Project icons

A project shows the favicon of its site. The panel asks the site itself, at the project's main domain, after a deploy or a rollback and once a week. No favicon service is used. It needs `https://` with a certificate the panel trusts.

If the site is on a private network, the panel doesn't ask it and the project keeps its usual icon. To allow it, set `MONITORS_ALLOW_PRIVATE=true` in `/opt/serveros/.env`, which also lets monitors and integrations use private addresses.

## What your install sends

Once a day, at a minute picked from its install id, your install sends serveros.com an anonymous ping, so we know how many installs there are, which versions they run and which one-click apps get used. It's a small JSON POST to `https://serveros.com/api/installs/ping`, and this is all of it:

| Field             | What it is                                                                                                                                      |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `install_id`      | A random id (a UUID) made for your install the first time it starts, kept in its database. It isn't made from anything about you or the server. |
| `version`         | The panel's version, like `1.2.0`.                                                                                                              |
| `edition`         | `self-hosted`.                                                                                                                                  |
| `licensed`        | `true` if a workspace on the install has a good ServerOS Business license, otherwise `false`.                                                   |
| `workspaces`      | How many workspaces there are.                                                                                                                  |
| `users`           | How many people have an account.                                                                                                                |
| `machines`        | How many machines are connected.                                                                                                                |
| `active_machines` | How many of them were seen in the last 7 days.                                                                                                  |
| `apps`            | How often each app from ServerOS's one-click catalog was deployed, like `{"postgres": 3}`. Apps you add yourself are never counted.             |

The `apps` totals also show the people who make those apps how often they're used.

Nothing else: no names, emails, domains, hostnames, IP addresses or workspace names. serveros.com doesn't keep the address the ping comes from, or its headers. If it can't be sent, nothing happens: it gives up after a few seconds, writes a line to the log and tries again the next day.

To see exactly what your install would send, without sending it:

```sh
serveros-panel artisan install:ping --show
```

`serveros-panel artisan install:ping` sends it now.

**To turn it off**, add this to `/opt/serveros/.env`, then `cd /opt/serveros && docker compose up -d`:

```sh
SERVEROS_TELEMETRY=false
```

On a plain server, add the same line to the panel's `.env` (and run `php artisan config:cache` again if you cache the config). With it off, nothing is sent, and `install:ping` won't send it either. If you activate a license key, serveros.com's license server still knows that key is in use, since activating and the daily license check-in go there too.

### Crash reports from your machines

These are separate from the ping, and `SERVEROS_TELEMETRY=false` doesn't stop them. When the daemon on a machine crashes or logs an error, it sends a short report to our Sentry project, which is hosted in the EU. A report has the error, the daemon's version and the machine's id in your panel. Hostnames, IP addresses and users are left out, and anything that looks like a token, key or password is replaced before it leaves the machine.

They're on unless you turn them off, and new installs ask about them during setup. Any one of these stops them:

- **Error reports** in the machine's policy, in the panel.
- `enabled = false` under `[error_reports]` in `/etc/serveros/daemon.toml` on the machine.
- `SERVEROS_ERROR_REPORTS=0` in the daemon's environment. This one always wins.

To get the reports yourself instead, set `SERVEROS_SENTRY_DSN` in the daemon's environment to your own Sentry project's address.

The panel doesn't send us its own errors. They're in its log, on your server.

### Security checks

The panel looks for known vulnerabilities in what your machines run. To do that it sends the names and versions of their packages to `https://api.osv.dev`, which is run by Google: the ones with an update waiting, and the ones inside your container images. No machine name, address or workspace goes with them. It also downloads the public lists at `cisa.gov`, `nvd.nist.gov` and `first.org`, which are told nothing about you except the CVE numbers it asks for.

`CVE_WATCH=false` in `.env` stops all of it, and the panel then can't tell you about vulnerabilities.

### Other requests

These carry on with `SERVEROS_TELEMETRY=false` too, since updates depend on them:

- Every hour the panel asks `https://api.github.com/repos/serveroshq/panel/releases` for recent ServerOS releases, so Settings › General can say when there's one to update to. `SERVEROS_UPDATE_FEED_URL` points it somewhere else; set it empty to stop it.
- Every hour the panel connects to its own address over HTTPS to read when its certificate expires, for Settings › General. With fewer than 14 days left it adds a warning to Activity once a day. Behind a Cloudflare Tunnel it skips this, since Cloudflare serves the certificate.
- When machine enrollment is enabled, the panel also checks the gateway every hour, even behind a tunnel. Activity warns once a day if the gateway is unreachable, its certificate covers another name or it has fewer than 14 days left. Compose connects to `host.docker.internal` by default. For a remote gateway, set `DAEMON_GATEWAY_PROBE_HOST=` in `.env` to use the advertised host, or set it to a different address. The panel always checks the certificate against the advertised name.
- Every hour the panel asks `https://serveros.com/api/daemon/releases/latest` for the newest daemon release, so it can offer your machines updates. It's a plain GET with the channel and CPU type in the query. `DAEMON_RELEASE_FEED_URL` points it somewhere else; set it empty to stop it. Releases already copied stay until removed (see [Connecting machines](#connecting-machines)).
- Your machines download the daemon from `https://releases.serveros.com` when they connect and when they update. `DAEMON_RELEASES_URL` changes where from (see [Connecting machines](#connecting-machines) for the hosts a machine will update from).
- The panel asks the registry each of your container images came from, like Docker Hub, whether its tag has a newer image.

Services you connect yourself, like GitHub, an email provider or a backup destination, are sent what they need to work.

### AI models

Nothing goes to an AI model until you set one up: a key under **Settings › AI and MCP**, or `GROQ_API_KEY` in `.env`. After that, Ask AI, server fixes, machine readmes and the box in Explore where you say what you want to see each send what they need to the model's provider:

- What you typed, and the page you're on.
- The names of your machines, apps and services, and the figures the question is about.
- Log lines and traces, when it reads them to answer. They go as your app wrote them, so a password in a log line goes too.

Pressing **Explain** on a chart works out what changed on your own server. Only asking Murphy about it sends anything. With Ollama on your own network, none of this leaves it.

## What your panel keeps

All of this is in your panel's database, on your server:

| What                   | How long                                                                                           |
| ---------------------- | -------------------------------------------------------------------------------------------------- |
| Your services' logs    | 30 days. `SERVEROS_SELF_HOSTED_LOG_RETENTION_DAYS` changes it.                                     |
| CPU, memory and disk   | 30 days.                                                                                           |
| Activity               | 365 days. `SERVEROS_SELF_HOSTED_ACTIVITY_RETENTION_DAYS` changes it.                               |
| Your apps' traces      | 7 days, and only on machines you turn them on for. `OTEL_KEEP_DAYS` changes it.                    |
| Request counts         | 30 days, by the hour after the first week. `OTEL_COUNT_DAYS` changes it.                           |
| Your own metrics       | 14 days, by five minutes after the first two days. `OTEL_METRIC_DAYS` changes it.                  |
| The panel's own errors | In its containers' logs, for as long as Docker keeps those: `serveros-panel logs web` and `queue`. |

A trace is kept without headers, query strings, signed in users or the values in database queries. Error messages are kept as your app wrote them. The panel keeps every request that failed or took over a second, and 5% of the rest, up to 20,000 a day. `OTEL_SLOW_MS`, `OTEL_SAMPLE_PERCENT` and `OTEL_TRACES_PER_DAY` change those.

Request counts are what the charts of your apps' requests are drawn from: how many requests, database queries and calls to other services each app made, how long they took and how many failed. The space they take grows with how many different routes and queries your apps have, not with how busy they are.

Your own metrics are figures your apps or scripts send, like orders or sign-ups. A workspace can have 500 combinations of a metric and its labels, and `OTEL_METRIC_SERIES` changes that.

## Sending traces, metrics and logs to your own service

In **Monitoring › Traces**, on the **Telemetry** tab, you can send what ServerOS collects to anything that takes OpenTelemetry over HTTP, like Grafana, Honeycomb, SigNoz or a collector of your own. Give it the address and any headers it needs, and pick traces, metrics or logs, for one machine, a tag or all of them. ServerOS sends a test before it saves.

- **Your apps.** Turn on **App traces** for a machine and ServerOS runs an OpenTelemetry Collector on it. Apps that already use OpenTelemetry send to it from their next deploy, with nothing to set. For the rest there's a tracer that watches from outside the app, which needs Linux 5.8 or newer and full access to the machine.
- **The panel itself.** Turn on **This panel’s own traces and logs** and it sends its own requests, database queries, queued jobs, log lines and errors too. The values in queries are left out, and secrets are taken out of errors and log lines. Only an install admin can turn this on, in a workspace they own.
- **A private address.** To send to something on your own network, like `http://10.0.0.5:4318`, set `MONITORS_ALLOW_PRIVATE=true` in `.env`.

Traces of your apps go straight from their machine to your service. The panel sends the rest, once a minute.

## Upgrading

```sh
serveros-panel upgrade latest
```

That backs up first, pulls the newest image, and restarts on it. The database migrations run as the panel starts. `serveros-panel upgrade 1.2.0` moves to a version of your choosing. Either one is kept in `.env` as `SERVEROS_IMAGE`, so a plain `serveros-panel upgrade` stays on it until you choose another. An update or rollback from the panel pins the version it installs the same way.

An image you built yourself can't be pulled. Build it under the new tag first, then run `serveros-panel upgrade` with that version: it says the pull failed and uses the image on the server. With no image by that name, or only the one already running, it stops and leaves `.env` as it was.

You can also update from the panel. When a new release is out, Settings › General and the home page say so, with an Update button. The button shows for the install's first account, in the workspaces it owns; to let someone else update, run `serveros-panel artisan admin:grant sam@example.com`. By default, the server starts the update within a minute. It runs `serveros-panel upgrade <version>` for you, so it backs up first, and the panel is unavailable for a minute or two while it restarts. Once it's back, the workspace's machines are sent the newest daemon, unless their machine policy updates them by itself already.

To plan the restart, choose **Later** in Settings › General and enter a time in your local time zone up to 30 days ahead. This works for updates and confirmed rollbacks. The updater picks it up on its first check at or after that time. You can **Cancel** it here until the updater starts. Only one request can wait at a time. If the panel version changes before then, the request fails and you need to choose a version again.

In Settings › General, Updates defaults to the newest stable release. You can choose another newer version from the last check. The updater pins the chosen image in `SERVEROS_IMAGE`, even if you tracked `latest`. Use the panel to choose another version later. A custom feed that returns only one release still works, but offers no history. If you deploy the image yourself, update the host script too. Older scripts ignore the chosen version on installs tracking `latest`.

If the check includes your version and the one before it, you can also choose **Roll back** and confirm. Only the preceding stable release is offered, even when you're up to date. This changes the image and leaves newer database migrations in place, so the older panel may fail to start. Keep a copy of the backup from **before the original update** outside the backups directory so retention cannot remove it. The backup made just before rolling back already includes those migrations.

If you need the earlier data, run `serveros-panel restore <backup>` manually on the server with that earlier backup. This recreates the database and restores storage from the backup. You lose changes made since then. The panel never restores data automatically.

The button needs the updater, which the install's cron runs every minute (`/etc/cron.d/serveros-panel`, logging to `/var/log/serveros-panel-update.log`). An install from before the updater gets it the night after its next `serveros-panel upgrade`, or right away with:

```sh
serveros-panel upgrade latest && serveros-panel schedule
```

Running the install command again brings it up to date too, keeping your settings, but without the backup first.

What's new and what's fixed in each version is in the [release notes](https://github.com/serveroshq/panel/releases).

On a plain server, back up first (below), then in the panel's folder, the code as the user that owns it and `php artisan` as the web server's user:

```sh
git pull
composer install --no-dev --optimize-autoloader --no-scripts
sudo -u www-data rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
sudo -u www-data php artisan package:discover
npm ci && npm run build
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize:clear
sudo -u www-data php artisan queue:restart
```

## Every night

At 03:17 the install's cron (`/etc/cron.d/serveros-panel`) runs `serveros-panel nightly`, which logs to `/var/log/serveros-panel-nightly.log`. The time can be changed in Settings › General (below). It does two things, each even if the other fails:

- **The gateway's certificate.** Your machines check the gateway against a certificate the panel makes for it, good for a year. Once it has less than 30 days left, a new one is made and the gateway restarts onto it, so machines reconnect within a few seconds. `serveros-panel gateway-certificate` does just this; the web container also checks as it starts.
- **A backup** (below).

If you run the compose file without the install script, run `serveros-panel nightly` (or `docker compose exec web serveros-entrypoint gateway-certificate`, then `docker compose restart gateway` when it prints `issued`) once a day yourself.

## Backups

The install backs up every night at 03:17 into `/opt/serveros/backups`, keeping the last 14. To change that, open Settings › General and find Backups: back up every day or once a week, at a time of your choice (in the server's time zone), keeping from 1 to 365. It shows for the install's first account and admins (`admin:grant`, above), in the workspaces they own. The updater writes the new time into the cron within a minute; on an install without the updater, it changes after the next backup, or right away with `serveros-panel schedule`. A weekly backup checks the gateway's certificate weekly too, which is still well before it runs out.

When the panel can't be asked (it's stopped, say), the cron keeps the time it has and backups keep the number it was last given (`SERVEROS_BACKUP_KEEP` in the cron file). A `serveros-panel backup` by hand while the panel is stopped removes no old backups.

To make one now:

```sh
serveros-panel backup
```

Each backup is a folder with three files:

- `database.dump`: the whole database (`pg_dump`, so it's safe while the panel runs).
- `storage.tar.gz`: uploads and the key your machines' certificates are signed with.
- `env`: your `.env`, with `APP_KEY`, which the database's secrets can't be read without.

Copy them somewhere off the server, like any backup. To put one back (it replaces what's there now):

```sh
serveros-panel restore 20261109-031700
```

If you move to a new server, install there first with the same domain, copy the backup's `env` over `/opt/serveros/.env`, run `docker compose up -d` in `/opt/serveros`, then restore.

### Restoring a backup from a destination

A backup sent to a destination is one encrypted file, `<when>.tar.enc`, which only its recovery key opens.

1. On a new server, install first, with the same domain.
2. Download the `<when>.tar.enc` you want, from your storage's dashboard or with a tool like `aws s3 cp` or `rclone`.
3. Open it with the recovery key:

    ```sh
    serveros-panel decrypt /root/20261109-031700.tar.enc
    ```

    It asks for the key and opens the backup into `/opt/serveros/backups/20261109-031700`. The key goes to the panel on standard input, never on a command line. To run it without a prompt, set `SERVEROS_BACKUP_KEY`, but not on the command line itself, where it stays in the shell's history: `read -rs SERVEROS_BACKUP_KEY; export SERVEROS_BACKUP_KEY`. If the file was changed, is incomplete or holds anything but the three files, nothing is kept.

4. On a new server, copy the backup's `env` over `/opt/serveros/.env` and run `docker compose up -d` in `/opt/serveros`, as when moving (above).
5. `serveros-panel restore 20261109-031700`.

On the server the backup came from, `serveros-panel restore /root/20261109-031700.tar.enc` does steps 3 and 5 together.

On a plain server, back up the same three things yourself: the database (`pg_dump` or `mysqldump`, or the SQLite file), the panel's `storage` folder, and its `.env`.

## Day to day

```sh
serveros-panel status            # what's running
serveros-panel logs web          # follow one container's logs
serveros-panel artisan about     # an artisan command in the panel
serveros-panel share-ports       # let apps on this server have addresses too
serveros-panel restart
```

## When something's wrong

Open Settings › General › Panel health as an install admin. The panel warns admins in Activity once a day for each problem. It checks the volume holding the storage folder hourly and warns at 90% used.

The scheduler checks in every minute and queues a small job to check the worker. The queue worker checks the scheduler every five minutes. If the scheduler misses three minutes, the worker or anyone opening General as an install admin triggers a warning. Check `serveros-panel logs scheduler`. The panel waits for the scheduler to resume before assessing the queue. The hourly check warns after 45 minutes without a completed heartbeat job, allowing time for long jobs. Check `serveros-panel logs queue`.

Run `serveros-panel artisan panel:check-health` to check manually.

- **The browser says the certificate is wrong, or the page won't load.** Check both DNS records point at the server, and that ports 80 and 443 are open: Let's Encrypt checks the name from the internet before it gives a certificate. `serveros-panel logs web` says what it tried.
- **The panel doesn't load since it shares its ports with your apps.** `systemctl status caddy` and `journalctl -u caddy` say why. `sudo serveros-panel share-ports off` puts the panel back on ports 80 and 443. What the panel did by itself is in `/var/log/serveros-panel-update.log`.
- **Machines won't connect.** Port 8443 must be open, and `serveros-panel logs gateway` should show the gateway listening. The install command only works for 15 minutes: make a new one if it's older.
- **Emails don't arrive.** See [Email](#email); until it's set up, they're only in the log.
- **"no configuration file provided: not found" when starting ServerOS.** If Docker was installed as a snap (`snap install docker`), snap confinement prevents Docker Compose from reading files in `/opt/serveros`. Either uninstall the snap and install Docker from [Docker's repository](https://get.docker.com) (or `apt`), or install ServerOS into a non-hidden directory under your home folder with `--dir=/home/username/serveros`.

## Workspace addresses

Each workspace opens at a path on the panel's domain: `https://panel.example.com/acme`, `https://panel.example.com/acme/machines` and so on. Account pages (sign in, `/dashboard`, `/workspaces`, `/settings/profile`) are on the same domain, so workspace names can't be words the panel uses itself, like `login` or `settings`.

To open workspaces on another name, set `DASHBOARD_DOMAIN` in `.env`, like `DASHBOARD_DOMAIN=cloud.example.com`, and point that name at the server too. Signing in carries over by itself to a name under the panel's. For one beside it (the panel on `panel.example.com`, workspaces on `cloud.example.com`), set `SESSION_DOMAIN=.example.com` too. ServerOS on serveros.com uses `cloud.serveros.com`.

The panel's sign-in cookie stays on the panel's own address, so an app on `blog.panel.example.com` never gets it. With `DASHBOARD_DOMAIN` it has to go to every name under the one they share, so don't put apps you don't trust there.

Installs from before this change opened each workspace on its own subdomain (`acme.panel.example.com`). Those addresses still work if you keep the `*.panel.example.com` DNS record: they redirect to the new address, keeping the path, and AI apps connected to `https://acme.panel.example.com/mcp` keep working there. New connections use `https://panel.example.com/acme/mcp`. Without the wildcard record, old links and old AI app connections stop working, so reconnect those apps from Settings › AI and MCP.

Before updating, run `php artisan workspaces:reserved-slugs` (in the image: `docker compose exec web php artisan workspaces:reserved-slugs`). It lists any workspace whose name is now a reserved word. Rename those in their settings first, or their dashboard can't open.

## Trying it on your own computer

For a look before you put it on a server, install it on your computer with `--local`. It runs on Linux, or on a Mac with Docker Desktop, needs no root, and lives in `~/serveros`:

```sh
curl -fsSL https://serveros.com/panel.sh | bash -s -- --local
```

Then open https://serveros.localhost in Chrome or Firefox (Safari doesn't open `.localhost` subdomains) and enter the setup code it shows. The certificate comes from Caddy on your computer, so the browser warns about it the first time; the script says how to trust it. Workspaces open at a path on it, like https://serveros.localhost/acme. Ports 80 and 443 need to be free: stop any other web server on your computer while you try it.

A local panel is for trying ServerOS: machines on the internet can't connect to it. Stop it with `cd ~/serveros && docker compose down`, or remove it with `docker compose down -v` and `rm -rf ~/serveros`.

## Building the community edition yourself

From a checkout of this repository, `docker/self-hosted/Dockerfile` builds the community edition: the open source panel, AGPL-3.0 only, with no paid code.

```sh
docker build -f docker/self-hosted/Dockerfile \
  --build-arg SERVEROS_VERSION=dev \
  -t serveros/panel:dev .
```

Run it with `--image` and `--version` on the install script, or `SERVEROS_IMAGE` in `.env`. The gateway is built from the daemon's repository at the tag in `DAEMON_REF`, and the build checks it's still the commit in `DAEMON_COMMIT`.

The official image is built by ServerOS the same way, from a checkout that also requires the commercial `serveroshq/panel-ee` package, which is why it has the paid features and this one doesn't.

Every install is the self-hosted edition (`SERVEROS_EDITION=self-hosted`) unless it says otherwise, and the image sets it too. That's what turns off what only makes sense on serveros.com (`App\Support\Edition`): the trial and the welcome flow's plan step, billing, and certificates for any subdomain (only the install's own names, and the old workspace subdomains that now redirect, get one). serveros.com sets `SERVEROS_EDITION=cloud`. What each workspace may use is `App\Support\Entitlements` (`SelfHostedEntitlements`), with the limits in `config/serveros.php` (`self_hosted`): machines and AI tool calls are unlimited, and the rest can be changed with the `SERVEROS_SELF_HOSTED_*` settings.
