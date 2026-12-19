#!/usr/bin/env bash
# Install ServerOS on your own server, with Docker:
#
#   curl -fsSL https://serveros.com/panel.sh | sudo bash
#
# It asks for the domain and your email, or takes them as options:
#
#   curl -fsSL https://serveros.com/panel.sh | sudo bash -s -- --domain=panel.example.com --email=you@example.com
#
# or from a checkout: sudo bash docker/self-hosted/install.sh --domain=... --email=...
#
# It runs the official image, ghcr.io/serveroshq/panel: the open source
# panel (AGPL-3.0) plus the paid features, in the commercial panel-ee
# package under its own license. Without a license key it works exactly
# like the community edition; add a key in Settings › License to turn the
# paid features on. --image runs another, like a community edition you
# built from source (docs/self-hosting.md, "Editions").
#
# The panel answers on the domain, and each workspace at a path on it
# (panel.example.com/acme), so before you start point one record at this
# server: an A (or AAAA) record for panel.example.com. Ports 80 and 443
# (the panel, with free Let's Encrypt certificates) and 8443 (where your
# machines connect) must be open.
#
# No domain yet? Leave --domain out where nobody can be asked (a server
# template's first boot, say), press Enter when it asks, or give the
# server's IP address. The panel then answers on a name made from the
# address, like 203-0-113-10.sslip.io, which always points at it. Move to
# your own domain later with: serveros-panel domain panel.example.com
#
# Behind a Cloudflare Tunnel instead (--tunnel-token), ports 80 and 443
# stay closed: cloudflared carries the panel's traffic and Cloudflare does
# HTTPS. Machines still connect to the gateway directly, on a name of its
# own that points at this server, DNS only (--gateway-host), port 8443.
#
# On a home network with no public domain (--local-certs), Caddy makes the
# panel's certificates itself, and machines pin its CA as they connect.
# Without --domain the panel answers on a name made from this server's
# address on the network, like 192-168-1-20.sslip.io.
#
# On a server with several IP addresses, --bind keeps the panel to one of
# them, so other programs can use ports 80, 443 and 8443 on the rest.
#
# Options:
#   --domain=NAME      the panel's address (without one, a name made from
#                      the server's IP address)
#   --email=ADDRESS    for Let's Encrypt's expiry notices (required with a
#                      domain of your own, unless behind a tunnel or with
#                      --local-certs)
#   --tunnel-token=TOKEN
#                      run behind this Cloudflare Tunnel (the token from the
#                      tunnel's install command in Cloudflare, Networking > Tunnels)
#   --gateway-host=NAME
#                      where machines connect, behind a tunnel (like
#                      gateway.example.com, DNS only, pointing here)
#   --local-certs      a home network: Caddy's own certificates instead of
#                      Let's Encrypt's
#   --bind=ADDRESS     listen on this IP address only, for a server with
#                      several (the panel on 80 and 443, machines on 8443)
#   --dir=PATH        where it lives (default /opt/serveros)
#   --version=X.Y.Z    an image version instead of the latest
#   --image=NAME       another image (default ghcr.io/serveroshq/panel,
#                      the official one); switches an install to it
#   --local            try it on this computer (Linux, or a Mac with Docker
#                      Desktop): at serveros.localhost, with certificates
#                      made here, in ~/serveros, no root needed. Machines on
#                      the internet can't connect to a local panel.
#   --check            only report what this computer has (system, memory,
#                      disk, Docker, ports, address) and change nothing
#
# Running it again keeps your settings and data, and brings the install up
# to date. Afterwards, serveros-panel does upgrades and backups.
set -euo pipefail

DOMAIN="${SERVEROS_DOMAIN:-}"
EMAIL="${ACME_EMAIL:-}"
DIR="${SERVEROS_DIR:-}"
IMAGE_NAME="ghcr.io/serveroshq/panel"
VERSION="latest"
IMAGE_GIVEN=0
TUNNEL_TOKEN="${CLOUDFLARE_TUNNEL_TOKEN:-}"
GATEWAY_HOST="${SERVEROS_GATEWAY_HOST:-}"
LOCAL_CERTS=0
LOCAL=0
CHECK=0
BIND="${SERVEROS_BIND:-}"

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
fail() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

for arg in "$@"; do
    case "$arg" in
        --domain=*) DOMAIN="${arg#--domain=}" ;;
        --email=*) EMAIL="${arg#--email=}" ;;
        --dir=*) DIR="${arg#--dir=}" ;;
        --version=*) VERSION="${arg#--version=}"; VERSION="${VERSION#v}" ;;
        --image=*) IMAGE_NAME="${arg#--image=}"; IMAGE_GIVEN=1 ;;
        --tunnel-token=*) TUNNEL_TOKEN="${arg#--tunnel-token=}" ;;
        --gateway-host=*) GATEWAY_HOST="${arg#--gateway-host=}" ;;
        --local-certs) LOCAL_CERTS=1 ;;
        --bind=*) BIND="${arg#--bind=}" ;;
        --local) LOCAL=1 ;;
        --check) CHECK=1 ;;
        -h|--help) sed -n '2,/^set -euo pipefail$/p' "$0" 2>/dev/null | sed '$d' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) fail "unknown option $arg (see --help)" ;;
    esac
done
IMAGE="${IMAGE_NAME}:${VERSION}"
OS="$(uname -s)"
if [ -z "$DIR" ]; then
    if [ "$LOCAL" = 1 ]; then DIR="$HOME/serveros"; else DIR=/opt/serveros; fi
fi

is_ipv4() { printf '%s' "$1" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$'; }
is_ipv6() { printf '%s' "$1" | grep -Eq '^[0-9A-Fa-f]{0,4}(:[0-9A-Fa-f]{0,4}){2,7}$'; }
# An IPv6 address as ss and ip print it (RFC 5952: lower case, no leading
# zeros, the longest run of zero groups as ::), so two spellings of one
# address compare equal.
ipv6_canonical() {
    printf '%s\n' "$1" | awk '{
        a = tolower($0); n = 0
        if (index(a, "::")) {
            left = substr(a, 1, index(a, "::") - 1); right = substr(a, index(a, "::") + 2)
            nl = left == "" ? 0 : split(left, L, ":"); nr = right == "" ? 0 : split(right, R, ":")
            for (i = 1; i <= nl; i++) g[++n] = L[i]
            for (i = 1; i <= 8 - nl - nr; i++) g[++n] = "0"
            for (i = 1; i <= nr; i++) g[++n] = R[i]
        } else {
            n = split(a, g, ":")
        }
        for (i = 1; i <= n; i++) { sub(/^0+/, "", g[i]); if (g[i] == "") g[i] = "0" }
        best = 0; start = 0; run = 0
        for (i = 1; i <= n; i++) {
            if (g[i] == "0") { run++; if (run > best) { best = run; start = i - run + 1 } } else run = 0
        }
        out = ""
        if (best >= 2) {
            for (i = 1; i < start; i++) out = out (i > 1 ? ":" : "") g[i]
            out = out "::"
            for (i = start + best; i <= n; i++) out = out g[i] (i < n ? ":" : "")
        } else {
            for (i = 1; i <= n; i++) out = out (i > 1 ? ":" : "") g[i]
        }
        print out
    }'
}
# A private address: behind NAT, so the internet reaches this server on
# another one.
is_private() { printf '%s' "$1" | grep -Eqi '^(10\.|127\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|f[cd]|fe80:|::1$)'; }

# Whether this server has an address, so Docker can listen on it.
has_address() {
    if command -v ip >/dev/null 2>&1; then
        ip -o addr show 2>/dev/null | awk '{print $4}' | sed 's#/.*##' | grep -qixF "$1"
    elif command -v ifconfig >/dev/null 2>&1; then
        ifconfig 2>/dev/null | awk '$1 == "inet" || $1 == "inet6" {print $2}' | sed 's/%.*//' | grep -qixF "$1"
    fi
}

# Whether a port is taken, and by what when that can be seen. With an
# address, only by a program listening on that address or on all of them.
port_owner() {
    local listening owner
    if command -v ss >/dev/null 2>&1; then
        listening="$(ss -ltnpH "sport = :$1" 2>/dev/null | only_on 4 "${2:-}")"
        owner="$(printf '%s\n' "$listening" | sed -n 's/.*users:((\"\([^\"]*\)\".*/\1/p' | head -n1)"
    elif command -v lsof >/dev/null 2>&1; then
        listening="$(lsof -nP -iTCP:"$1" -sTCP:LISTEN 2>/dev/null | awk 'NR > 1' | only_on 9 "${2:-}")"
        owner="$(printf '%s\n' "$listening" | awk 'NR == 1 {print $1}')"
    else
        return 1
    fi
    [ -n "$listening" ] || return 1
    printf '%s' "$owner"
}
# port_number SETTING DEFAULT: the port in PORT or ADDRESS:PORT.
port_number() {
    local port="${1##*:}"
    printf '%s' "${port:-$2}"
}
# only_on COLUMN ADDRESS: the listeners whose local address (in that column)
# is ADDRESS or every address. Without one, all of them.
only_on() {
    awk -v column="$1" -v address="$2" '{
        here = tolower($column); sub(/:[0-9]+$/, "", here); sub(/%.*/, "", here); gsub(/[][]/, "", here)
        if (address == "" || here == tolower(address) || here == "*" || here == "0.0.0.0" || here == "::") print
    }'
}

# --bind: one of this server's addresses, with or without brackets.
BIND="${BIND#[}"
BIND="${BIND%]}"
if [ -n "$BIND" ]; then
    is_ipv4 "$BIND" || is_ipv6 "$BIND" || fail "\"$BIND\" isn't an IP address. Give one of this server's, like --bind=203.0.113.10"
    ! is_ipv6 "$BIND" || BIND="$(ipv6_canonical "$BIND")"
    case "$BIND" in
        0.0.0.0|::) fail "--bind takes one of the server's addresses. Leave it out to listen on all of them." ;;
    esac
    [ "$LOCAL" = 0 ] || fail "--bind is for a server with several addresses. A local panel answers on this computer."
    case "${HTTP_PORT:-}${HTTPS_PORT:-}${GATEWAY_PORT:-}" in
        *:*) fail "give the address once, with --bind, and only port numbers in HTTP_PORT, HTTPS_PORT and GATEWAY_PORT." ;;
    esac
fi

# --check: a report for whoever is setting this up (or the AI helping
# them), one setting per line. It changes nothing and needs no root.
if [ "$CHECK" = 1 ]; then
    report() { printf '%s=%s\n' "$1" "$2"; }
    report os "$OS"
    report arch "$(uname -m)"
    [ ! -r /etc/os-release ] || report distro "$(. /etc/os-release; printf '%s %s' "${ID:-}" "${VERSION_ID:-}")"
    report cpus "$(getconf _NPROCESSORS_ONLN 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null || echo 0)"
    if [ -r /proc/meminfo ]; then
        report memory_mb "$(awk '/^MemTotal:/ {print int($2 / 1024)}' /proc/meminfo)"
    else
        report memory_mb "$(( $(sysctl -n hw.memsize 2>/dev/null || echo 0) / 1048576 ))"
    fi
    where="$DIR"
    while [ ! -d "$where" ]; do where="$(dirname "$where")"; done
    report disk_free_mb "$(df -Pk "$where" | awk 'NR==2 {print int($4 / 1024)}')"
    if ! command -v docker >/dev/null 2>&1; then
        report docker none
    else
        report docker "$(docker version --format '{{.Server.Version}}' 2>/dev/null || echo not-running)"
        report compose "$(docker compose version --short 2>/dev/null || echo none)"
        case "$(command -v docker)" in /snap/*) report docker_snap yes ;; esac
    fi
    report root "$([ "$(id -u)" -eq 0 ] && echo yes || echo no)"
    report sudo "$( (sudo -n true) >/dev/null 2>&1 && echo yes || echo no)"
    report systemd "$(command -v systemctl >/dev/null 2>&1 && echo yes || echo no)"
    report dir "$DIR"
    if [ -f "$DIR/compose.yaml" ]; then
        report installed yes
        report installed_domain "$(grep -E '^SERVEROS_DOMAIN=' "$DIR/.env" 2>/dev/null | tail -n1 | cut -d= -f2-)"
        report installed_image "$(grep -E '^SERVEROS_IMAGE=' "$DIR/.env" 2>/dev/null | tail -n1 | cut -d= -f2-)"
    else
        report installed no
    fi
    if [ -n "$BIND" ]; then
        report bind "$BIND"
        report bind_here "$(has_address "$BIND" && echo yes || echo no)"
    fi
    for port in 80 443 8443; do
        if owner="$(port_owner "$port" "$BIND")"; then report "port_$port" "busy${owner:+:$owner}"; else report "port_$port" free; fi
    done
    report public_ipv4 "$(curl -fsS4 --max-time 5 https://api.ipify.org 2>/dev/null || true)"
    report public_ipv6 "$(curl -fsS6 --max-time 5 https://api6.ipify.org 2>/dev/null || true)"
    exit 0
fi

if [ "$LOCAL" = 1 ]; then
    case "$OS" in
        Linux|Darwin) ;;
        *) fail "--local runs on Linux or a Mac." ;;
    esac
    docker info >/dev/null 2>&1 || [ "$(id -u)" -eq 0 ] || [ "$OS" = Darwin ] \
        || fail "Docker needs root here: run it with sudo, or add yourself to the docker group."
else
    [ "$(id -u)" -eq 0 ] || fail "run it as root (with sudo)."
    [ "$OS" = "Linux" ] || fail "ServerOS self-hosting runs on Linux. To try it on this computer, add --local."
fi

# Docker installed via snap runs confined and cannot read outside /home (e.g. /opt/serveros).
docker_bin="$(command -v docker 2>/dev/null || true)"
docker_target="$(readlink -f "$docker_bin" 2>/dev/null || true)"
is_docker_snap=0
case "$docker_bin" in
    /snap/*) is_docker_snap=1 ;;
esac
case "$docker_target" in
    /snap/*|*/snap|*/snapd) is_docker_snap=1 ;;
esac
if [ "$is_docker_snap" = 1 ]; then
    abs_dir="$(realpath -m -- "$DIR")"
    user_example="${SUDO_USER:-username}"
    [ "$user_example" != "root" ] || user_example="username"
    case "$abs_dir" in
        /home/*)
            case "$abs_dir" in
                */.*|*/.*/*)
                    fail "Docker was installed as a snap, which cannot access hidden directories in /home due to snap confinement. Use a non-hidden path like --dir=/home/$user_example/serveros, or install Docker from https://get.docker.com."
                    ;;
            esac
            ;;
        *)
            fail "Docker was installed as a snap, which cannot access $DIR due to snap confinement. Install Docker from https://get.docker.com (or https://docs.docker.com/engine/install/), or run with --dir=/home/$user_example/serveros."
            ;;
    esac
fi

ask() {
    # ask VAR "Question": from the terminal, even when piped from curl.
    local answer=""
    if (: < /dev/tty) 2>/dev/null; then
        read -r -p "$2 " answer < /dev/tty || true
    fi
    printf -v "$1" '%s' "$answer"
}

# An existing install keeps its settings.
if [ -f "$DIR/.env" ]; then
    existing() { grep -E "^$1=" "$DIR/.env" | tail -n1 | cut -d= -f2- || true; }
    DOMAIN="${DOMAIN:-$(existing SERVEROS_DOMAIN)}"
    EMAIL="${EMAIL:-$(existing ACME_EMAIL)}"
    TUNNEL_TOKEN="${TUNNEL_TOKEN:-$(existing CLOUDFLARE_TUNNEL_TOKEN)}"
    GATEWAY_HOST="${GATEWAY_HOST:-$(existing SERVEROS_GATEWAY_HOST)}"
    BIND="${BIND:-$(existing SERVEROS_BIND)}"
    [ -z "$(existing DAEMON_PANEL_CA)" ] || LOCAL_CERTS=1
fi
if [ -n "$BIND" ] && ! has_address "$BIND"; then
    fail "this server doesn't have the address $BIND, so nothing could listen on it. Give one of its own with --bind (ip addr lists them)."
fi
# Where the internet reaches the panel: the address it listens on, unless
# that's a private one behind NAT.
PUBLIC_BIND=""
[ -z "$BIND" ] || is_private "$BIND" || PUBLIC_BIND="$BIND"
# The whole install command pasted: the token is its last word.
TUNNEL_TOKEN="$(printf '%s' "$TUNNEL_TOKEN" | awk '{print $NF}')"
TUNNEL=0
[ -z "$TUNNEL_TOKEN" ] || TUNNEL=1
[ "$TUNNEL" = 0 ] || [ "$LOCAL_CERTS" = 0 ] || fail "--local-certs is for a home network. Behind a tunnel, Cloudflare does HTTPS, so leave it out."

# The name sslip.io answers for an address: 203.0.113.10 is
# 203-0-113-10.sslip.io.
ip_domain() { printf '%s.sslip.io' "$(printf '%s' "$1" | tr '.:' '--')"; }

# This server's address on its own network: the one it reaches the default
# route from, so not a Docker bridge's.
lan_ip() {
    local found
    found="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") {print $(i + 1); exit}}' || true)"
    [ -n "$found" ] || found="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
    printf '%s' "$found"
}

is_domain() { printf '%s' "$1" | grep -Eq '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'; }
bare() { printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed -E -e 's#^https?://##' -e 's#/.*$##' -e 's#:[0-9]*$##'; }

[ "$LOCAL" = 0 ] || [ -n "$DOMAIN" ] || DOMAIN=serveros.localhost
[ -n "$DOMAIN" ] || ask DOMAIN "The panel's domain (like panel.example.com), or press Enter to use this server's IP address for now:"
DOMAIN="$(bare "$DOMAIN")"
# No domain, or an IP address: a name made from the address, which needs no
# DNS. Behind a tunnel the names are Cloudflare's, so that needs a domain.
IP_DOMAIN=0
[ "$LOCAL" = 0 ] || [ "$LOCAL_CERTS" = 0 ] || fail "--local is for trying it on this computer and --local-certs for a server on a home network. Use one of them."
if [ "$LOCAL" = 0 ] && [ "$TUNNEL" = 0 ] && { [ -z "$DOMAIN" ] || is_ipv4 "$DOMAIN"; }; then
    address="${DOMAIN:-$PUBLIC_BIND}"
    if [ "$LOCAL_CERTS" = 1 ]; then
        [ -n "$address" ] || address="$BIND"
        [ -n "$address" ] || address="$(lan_ip)"
        [ -n "$address" ] || fail "couldn't find this server's address on your network. Give it with --domain=192.168.1.20"
    fi
    [ -n "$address" ] || address="$(curl -fsS4 --max-time 5 https://api.ipify.org 2>/dev/null || true)"
    [ -n "$address" ] || address="$(curl -fsS6 --max-time 5 https://api6.ipify.org 2>/dev/null || true)"
    [ -n "$address" ] || fail "couldn't find this server's public address. Give the panel a domain with --domain=panel.example.com"
    DOMAIN="$(ip_domain "$address")"
    IP_DOMAIN=1
    say "No domain given: the panel will answer on $DOMAIN"
fi
case "$DOMAIN" in *.sslip.io) IP_DOMAIN=1 ;; esac
is_domain "$DOMAIN" || fail "\"$DOMAIN\" isn't a domain name. Use --domain=panel.example.com"
if [ "$LOCAL" = 1 ]; then
    [ "$TUNNEL" = 0 ] || fail "--local and --tunnel-token don't go together: a tunnel is for a server on the internet."
    case "$DOMAIN" in
        localhost|*.localhost) ;;
        *) fail "a local panel answers on a .localhost name (like serveros.localhost), which always points at this computer." ;;
    esac
elif [ "$TUNNEL" = 1 ]; then
    printf '%s' "$TUNNEL_TOKEN" | grep -Eq '^[A-Za-z0-9+/=_-]{40,4096}$' \
        || fail "that isn't a Cloudflare Tunnel token. Copy it from the tunnel's install command in Cloudflare (Networking > Tunnels)."
    [ -n "$GATEWAY_HOST" ] || ask GATEWAY_HOST "Where machines connect, a name pointing straight at this server, DNS only (like gateway.example.com):"
    GATEWAY_HOST="$(bare "$GATEWAY_HOST")"
    is_domain "$GATEWAY_HOST" || fail "give the gateway a name with --gateway-host=gateway.example.com"
    [ "$GATEWAY_HOST" != "$DOMAIN" ] || fail "machines can't connect through the tunnel, so the gateway needs a name of its own, not $DOMAIN (like gateway.example.com)."
elif [ "$LOCAL_CERTS" = 0 ]; then
    [ -n "$EMAIL" ] || ask EMAIL "Your email, for Let's Encrypt:"
    # On the server's own address there may be nobody to ask yet: the
    # certificate needs no email, only its expiry notices do.
    [ "$IP_DOMAIN" = 1 ] && [ -z "$EMAIL" ] || printf '%s' "$EMAIL" | grep -q '@' || fail "give an email address with --email=you@example.com"
fi

# Docker, with Compose.
if ! command -v docker >/dev/null 2>&1; then
    [ "$OS" = Linux ] || fail "Docker isn't installed. Install Docker Desktop (https://www.docker.com/products/docker-desktop/), start it, then run this again."
    [ "$(id -u)" -eq 0 ] || fail "Docker isn't installed. Run this with sudo to install it, or install Docker first."
    say "Installing Docker"
    curl -fsSL https://get.docker.com | sh
fi
docker info >/dev/null 2>&1 || fail "Docker isn't running. Start it (Docker Desktop on a Mac), then run this again."
docker compose version >/dev/null 2>&1 || fail "Docker Compose v2 isn't installed (the docker-compose-plugin package)."
! command -v systemctl >/dev/null 2>&1 || [ "$(id -u)" -ne 0 ] || systemctl enable --now docker >/dev/null 2>&1 || true

# Ports another program already holds. HTTP_PORT, HTTPS_PORT and
# GATEWAY_PORT move them, for a local panel next to another web server. With
# --bind, only a program on that address (or on all of them) is in the way.
if [ ! -f "$DIR/compose.yaml" ]; then
    # Behind a tunnel the panel only listens on this server, on 18080 and 18443.
    web_address="$BIND"
    ports="${HTTP_PORT:-80} ${HTTPS_PORT:-443} ${GATEWAY_PORT:-8443}"
    if [ "$TUNNEL" = 1 ]; then
        web_address=127.0.0.1
        ports="18080 18443 ${GATEWAY_PORT:-8443}"
    fi
    gateway_port="${GATEWAY_PORT:-8443}"
    for port in $ports; do
        port="${port##*:}"
        address="$web_address"
        [ "$port" != "${gateway_port##*:}" ] || address="$BIND"
        if owner="$(port_owner "$port" "$address")"; then
            fail "port $port is already in use${address:+ on $address}${owner:+ ($owner)}. ServerOS needs $(printf '%s' "$ports" | sed 's/ /, /g')${BIND:+ on $BIND}."
        fi
    done
fi

# DNS: a warning only, since it may still be on its way.
if [ "$LOCAL_CERTS" = 1 ]; then
    # On a home network the names point at this server's own address.
    public_ip="${BIND:-$(lan_ip)}"
elif [ -n "$PUBLIC_BIND" ]; then
    public_ip="$PUBLIC_BIND"
else
    public_ip="$(curl -fsS4 --max-time 5 https://api.ipify.org 2>/dev/null || true)"
fi
check_dns() {
    local name="$1" found
    if [ -n "$PUBLIC_BIND" ] || { [ "$LOCAL_CERTS" = 1 ] && [ -n "$BIND" ]; }; then
        # Listening on one address: one of the name's records must be it.
        found="$(getent ahosts "$name" 2>/dev/null | awk '{print $1}' | sort -u || true)"
        if [ -z "$found" ]; then
            warn "$name doesn't resolve yet. Add a record pointing at $public_ip."
        elif ! printf '%s\n' "$found" | grep -qixF "$public_ip"; then
            warn "$name points at $(printf '%s' "$found" | head -n1), not $public_ip, the address the panel listens on."
        fi
        return 0
    fi
    found="$(getent ahostsv4 "$name" 2>/dev/null | awk 'NR==1 {print $1}' || true)"
    if [ -z "$found" ]; then
        warn "$name doesn't resolve yet. Add an A record pointing at ${public_ip:-this server}."
    elif [ "$LOCAL_CERTS" = 1 ]; then
        case " $(hostname -I 2>/dev/null || true) " in
            *" $found "*) ;;
            *) warn "$name points at $found, not this server." ;;
        esac
    elif [ -n "$public_ip" ] && [ "$found" != "$public_ip" ]; then
        warn "$name points at $found, not this server ($public_ip)."
    fi
}
if [ "$LOCAL" = 1 ]; then
    : # .localhost always points at this computer.
elif [ "$TUNNEL" = 1 ]; then
    # The panel's names come from the tunnel's routes (set up
    # below); the gateway's must point here without Cloudflare's proxy.
    check_dns "$GATEWAY_HOST"
elif [ "$IP_DOMAIN" = 1 ]; then
    : # Made from the server's address, so it already points here.
else
    check_dns "$DOMAIN"
fi

mkdir -p "$DIR"
chmod 700 "$DIR"
cd "$DIR"

random() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }
# sed -i, the same on Linux and macOS, keeping the file's permissions.
sed_in() { sed "$1" "$2" > "$2.new" && cat "$2.new" > "$2" && rm -f "$2.new"; }

if [ ! -f .env ]; then
    say "Writing $DIR/.env"
    umask 077
    cat > .env <<EOF
# ServerOS, self-hosted. Change a setting, then: docker compose up -d
SERVEROS_DOMAIN=$DOMAIN
ACME_EMAIL=$EMAIL
SERVEROS_IMAGE=$IMAGE

# Generated for this install. Keep a copy somewhere safe: backups need
# APP_KEY to be read back.
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
DB_PASSWORD=$(random 24)
DAEMON_GATEWAY_SECRET=$(random 32)

# The key ServerOS signs daemon releases with. Machines check the daemon
# they download against it before installing it.
DAEMON_RELEASE_PUBKEY=5245716675785d7bf5dc36d783fa5c690c705da4d542082f398e3e79543d06f8

# Email, for invitations, alerts and password resets: set it up in the
# web installer, or here. Until it's set up, emails are only written to
# the log (docker compose logs queue).
# MAIL_MAILER=smtp
# MAIL_HOST=smtp.example.com
# MAIL_PORT=587
# MAIL_USERNAME=
# MAIL_PASSWORD=
# MAIL_FROM_ADDRESS=serveros@example.com
# MAIL_FROM_NAME=ServerOS

# Once a day the panel sends serveros.com an anonymous ping: a random id for
# this install, its version, whether it's licensed and how many workspaces,
# people and machines it has. Nothing that says who or where you are.
# See exactly what it sends: serveros-panel artisan install:ping --show
# Turn it off:
# SERVEROS_TELEMETRY=false
EOF
    umask 022
elif [ "$VERSION" != "latest" ] || [ "$IMAGE_GIVEN" = 1 ] || ! grep -q '^SERVEROS_IMAGE=' .env; then
    if grep -q '^SERVEROS_IMAGE=' .env; then
        sed_in "s|^SERVEROS_IMAGE=.*|SERVEROS_IMAGE=$IMAGE|" .env
    else
        printf 'SERVEROS_IMAGE=%s\n' "$IMAGE" >> .env
    fi
fi
IMAGE="$(grep -E '^SERVEROS_IMAGE=' .env | tail -n1 | cut -d= -f2-)"

# set_env KEY VALUE: replaces the setting, or adds it.
set_env() {
    local rest
    rest="$(grep -vE "^$1=" .env || true)"
    umask 077
    printf '%s\n%s=%s\n' "$rest" "$1" "$2" > .env.new && mv .env.new .env
    umask 022
}
if [ "$TUNNEL" = 1 ]; then
    # cloudflared (COMPOSE_PROFILES=tunnel) carries the panel's traffic, so the
    # panel only listens on this server. The gateway reaches the panel inside
    # Docker with Caddy's own certificate (local_certs), since Let's Encrypt
    # can't reach it here.
    set_env SERVEROS_TUNNEL cloudflare
    set_env CLOUDFLARE_TUNNEL_TOKEN "$TUNNEL_TOKEN"
    set_env SERVEROS_GATEWAY_HOST "$GATEWAY_HOST"
    set_env COMPOSE_PROFILES tunnel
    set_env HTTP_PORT 127.0.0.1:18080
    set_env HTTPS_PORT 127.0.0.1:18443
    set_env CADDY_GLOBAL_OPTIONS local_certs
    set_env GATEWAY_PANEL_CA /gateway/panel-ca.crt
fi
if [ "$LOCAL_CERTS" = 1 ]; then
    # A home network: Caddy makes the panel's certificates, the gateway
    # checks the panel against its CA, and machines pin it (DAEMON_PANEL_CA).
    set_env CADDY_GLOBAL_OPTIONS local_certs
    set_env GATEWAY_PANEL_CA /gateway/panel-ca.crt
    set_env DAEMON_PANEL_CA /gateway/panel-ca.crt
fi
if [ "$LOCAL" = 1 ]; then
    # Caddy makes the certificates itself, since Let's Encrypt can't reach
    # this computer. Browsers warn about them until its root is trusted.
    set_env SERVEROS_LOCAL true
    set_env CADDY_GLOBAL_OPTIONS local_certs
    set_env GATEWAY_PANEL_CA /gateway/panel-ca.crt
    for key in HTTP_PORT HTTPS_PORT GATEWAY_PORT; do
        eval "value=\${$key:-}"
        [ -z "$value" ] || set_env "$key" "$value"
    done
fi
# bind_settings: --bind's settings in .env. Docker publishes the panel's and
# the gateway's ports on that one address. Behind a tunnel the panel stays on
# 127.0.0.1 and only the gateway moves.
bind_settings() {
    current() { grep -E "^$1=" .env | tail -n1 | cut -d= -f2- || true; }
    on="$BIND"
    case "$BIND" in *:*) on="[$BIND]" ;; esac
    http="${HTTP_PORT:-$(current HTTP_PORT)}"
    https="${HTTPS_PORT:-$(current HTTPS_PORT)}"
    gateway="${GATEWAY_PORT:-$(current GATEWAY_PORT)}"
    set_env SERVEROS_BIND "$BIND"
    if [ "$TUNNEL" = 0 ]; then
        set_env HTTP_PORT "$on:$(port_number "$http" 80)"
        set_env HTTPS_PORT "$on:$(port_number "$https" 443)"
    fi
    [ -z "$gateway" ] || set_env GATEWAY_PORT "$(port_number "$gateway" 8443)"
    set_env GATEWAY_PUBLISH "$on:$(port_number "$gateway" 8443)"
}
grep -q '^DAEMON_RELEASE_PUBKEY=' .env || printf 'DAEMON_RELEASE_PUBKEY=%s\n' "5245716675785d7bf5dc36d783fa5c690c705da4d542082f398e3e79543d06f8" >> .env

say "Pulling $IMAGE"
if ! docker pull "$IMAGE"; then
    # An image built on this server (docker build) has nowhere to come from.
    docker image inspect "$IMAGE" >/dev/null 2>&1 || fail "couldn't pull $IMAGE, and there's no image by that name here."
    warn "couldn't pull $IMAGE: using the one already here."
fi
# The compose file and the serveros-panel command come from the image, so
# they always match the version that runs.
image_compose="$(docker run --rm --entrypoint cat "$IMAGE" /app/docker/self-hosted/compose.yaml)"
# An image from before tunnels (1.1.0 and older) has no cloudflared and can't
# serve the panel to one, so it would only fail to start.
if [ "$TUNNEL" = 1 ] && ! printf '%s' "$image_compose" | grep -q cloudflared; then
    fail "$IMAGE doesn't support Cloudflare Tunnels (1.2.0 and later do). Run the script again with --version=1.2.0, or a newer one."
fi
# An image from before --bind publishes the gateway on every address whatever
# .env says, so it isn't switched over halfway.
if [ -n "$BIND" ]; then
    printf '%s' "$image_compose" | grep -q GATEWAY_PUBLISH \
        || fail "$IMAGE can't keep the gateway to one address. Run the script again with a newer --version, or without --bind."
    bind_settings
fi
printf '%s\n' "$image_compose" > compose.yaml
# The serveros-panel command, on the PATH when this user may write there.
PANEL_BIN=/usr/local/bin/serveros-panel
if [ "$LOCAL" = 1 ] && ! { [ -d /usr/local/bin ] && [ -w /usr/local/bin ]; }; then
    PANEL_BIN="$DIR/serveros-panel"
fi
docker run --rm --entrypoint cat "$IMAGE" /app/docker/self-hosted/serveros-panel > "$PANEL_BIN"
chmod 755 "$PANEL_BIN"
# Only a compose file that gives Redis the password can have one.
if grep -q requirepass compose.yaml && ! grep -q '^REDIS_PASSWORD=.' .env; then
    sed_in '/^REDIS_PASSWORD=/d' .env
    printf 'REDIS_PASSWORD=%s\n' "$(random 24)" >> .env
fi

say "Starting ServerOS"
docker compose up -d --remove-orphans

tries=0
until docker compose exec -T web curl -fsS http://127.0.0.1:8081/up >/dev/null 2>&1; do
    tries=$((tries + 1))
    [ "$tries" -lt 150 ] || fail "the panel didn't start in 5 minutes. See what happened: serveros-panel logs web"
    sleep 2
done
docker compose exec -T web php artisan daemon:sync-releases --no-interaction >/dev/null 2>&1 \
    || warn "couldn't fetch the daemon releases from serveros.com yet. The panel tries again every hour; until then, machines can't connect."

# Every night (serveros-panel nightly): a new certificate for the gateway
# a month before its own runs out, then a backup of the database and
# storage, the last 14 kept. Written each time, so running the script
# again brings the schedule up to date.
if [ "$LOCAL" = 1 ]; then
    : # A panel to try out: backups by hand (serveros-panel backup).
elif grep -q '^    schedule) schedule ;;' "$PANEL_BIN"; then
    SERVEROS_DIR="$DIR" "$PANEL_BIN" schedule
elif [ -d /etc/cron.d ]; then
    cat > /etc/cron.d/serveros-panel <<EOF
# ServerOS: the gateway's certificate checked, then a backup into $DIR/backups (serveros-panel nightly).
SERVEROS_DIR=$DIR
17 3 * * * root /usr/local/bin/serveros-panel nightly >> /var/log/serveros-panel-nightly.log 2>&1
EOF
fi

# Until it's set up, the web installer asks for this.
code="$(docker compose exec -T web php artisan install:code --plain 2>/dev/null | tr -d '\r' | tail -n1 || true)"
if [ -n "$code" ]; then
    next="Open https://$DOMAIN to set it up, and enter this setup code:

      $code

  (see it again with: serveros-panel setup-code)"
else
    next="Open https://$DOMAIN and sign in."
fi

if [ "$LOCAL" = 1 ]; then
    url="https://$DOMAIN"
    [ "${HTTPS_PORT:-443}" = 443 ] || url="https://$DOMAIN:${HTTPS_PORT##*:}"
    cat <<EOF

  ServerOS is running on this computer.

  Open $url (in Chrome or Firefox: Safari doesn't open
  .localhost subdomains) and enter this setup code:

      ${code:-(run: cd $DIR && docker compose exec web php artisan install:code)}

  The certificate is made on this computer, so the browser warns about it
  the first time. To trust it, save Caddy's root certificate:

      cd $DIR && docker compose cp web:/data/caddy/pki/authorities/local/root.crt serveros-root.crt

  and add serveros-root.crt to your keychain (Mac) or your system's
  certificates (Linux).

  This panel is for trying ServerOS. Machines on the internet can't connect
  to it; to manage real servers, install it on a server with a domain.

  Stop it:    cd $DIR && docker compose down
  Start it:   cd $DIR && docker compose up -d
  Remove it:  cd $DIR && docker compose down -v && rm -rf $DIR

EOF
    exit 0
fi

# What to check afterwards, on the server's own address or a domain.
if [ "$IP_DOMAIN" = 1 ]; then
    direct_note="  $DOMAIN is made from this server's address, so it needs
  no DNS. Make sure ports 80, 443 and 8443 are open to the internet.

  To use your own domain, point an A record for it at this server, then
  (best before you connect machines):

      serveros-panel domain panel.example.com you@example.com"
else
    direct_note="  Make sure DNS has $DOMAIN pointing here, and that ports 80, 443 and
  8443 are open to the internet."
fi

cat <<EOF

  ServerOS is running.

  $next

$(if [ "$TUNNEL" = 1 ]; then cat <<TUNNEL_EOF
  In Cloudflare (Networking > Tunnels > your tunnel > Routes), add a
  published application for this name, with the service URL
  http://web:80:

      $DOMAIN

  Machines connect to $GATEWAY_HOST:8443 directly: give it an A record
  pointing at ${public_ip:-this server}, DNS only (grey cloud), and keep
  port 8443 open. Ports 80 and 443 can stay closed.
TUNNEL_EOF
elif [ "$LOCAL_CERTS" = 1 ]; then cat <<LOCAL_EOF
  Make sure $DOMAIN points at this server on your network (an sslip.io
  name already does), and that machines can reach ports 443 and 8443
  here. Browsers warn about the panel's certificate until you trust its
  CA: https://$DOMAIN/panel-ca.crt
LOCAL_EOF
else cat <<DIRECT_EOF
$direct_note
DIRECT_EOF
fi)

  Settings:   $DIR/.env (email, for one), then: cd $DIR && docker compose up -d
  Upgrades:   serveros-panel upgrade
  Backups:    serveros-panel backup (every night at 03:17 too, into $DIR/backups;
              change when in Settings › General)
  Gateway:    its certificate is renewed a month before it runs out (checked every night)
  Help:       serveros-panel help

EOF
