# OpenBao: from the catalog to a connected account

OpenBao is in the app catalog (Infrastructure). Deploying it gives you one node with its data on disk, behind the machine's proxy. This page is the rest: getting from that fresh install to an account under Integrations that ServerOS can sign in to. It is step 1 of [#158](https://github.com/serveroshq/panel/issues/158) written down; [integrations.md](integrations.md#secrets-openbao) has how the account works.

Give the app a domain when you deploy it. The proxy then serves it over HTTPS with its own certificate, which is the address you connect. ServerOS only connects OpenBao over HTTPS, and the certificate has to be from a public authority, like Let's Encrypt: the panel and the machines that fetch secrets both check it, and neither takes a private CA yet.

The panel's connection to OpenBao is HTTPS up to the proxy. Behind the proxy, OpenBao itself has no TLS: the proxy passes requests on, sign-ins included, over plain HTTP on the machine. OpenBao listens on port 8200 on every interface inside its container, and the machine publishes that port on `127.0.0.1` only; the proxy's HTTPS address is the one meant for other computers. On the machine itself it isn't private: a process on the machine, or a container that can reach the app's container, can talk to it over plain HTTP.

An account connected at an `http://` address before ServerOS required HTTPS shows Needs an https address under Integrations. On its page, give the HTTPS address (OpenBao's own, with no path after the host) and the secret ID or token again. ServerOS checks them and changes the account in place: it keeps its allowed paths, mount and sign-in. The secret versions apps last deployed with are dropped, since nothing proves the new address has the same history, and the next deploy records them again. Don't disconnect it to start over, since that deletes its allowed paths.

## 1. Initialise and unseal

Open `https://<your domain>/ui`. OpenBao asks how many key shares to make and how many unseal it, then shows the unseal keys and the root token once. Save them somewhere safe. ServerOS never sees or stores them, so nobody can recover them for you.

OpenBao starts sealed after every restart of the app or the machine. Unseal it again from `/ui` with the keys. While it is sealed nothing can sign in to it, and Check again on its account under Integrations says "That OpenBao is sealed".

## 2. Turn on audit

OpenBao records nothing until you give it an audit device, and ServerOS has no other proof of what was read. Do this before step 3, so the first sign-in is recorded. Declare the devices in the server's config file instead of enabling them through the API (or see the first note below): they are then there after every restart (but not after the catalog replaces the file, see the first note below), and OpenBao has to be told to allow the API way (`unsafe_allow_api_audit_creation`) because it lets whoever can use it write files anywhere on the host. Add these to the `openbao.hcl` the catalog app uses, then restart the app and unseal it (devices are enabled on the active node at start, and on a SIGHUP):

```hcl
# One device on the data volume, which survives restarts...
audit "file" "disk" {
  description = "Audit log on the data volume"
  options {
    file_path = "/openbao/file/audit.log"
  }
}

# ...and one that fails separately: the container's output.
audit "file" "stdout" {
  description = "Audit log to the container's output"
  options {
    file_path = "stdout"
  }
}
```

- **Deploying from the catalog again removes them, and the proxy setting below.** Every deploy writes the template's `openbao.hcl` over the one on the machine, and so does Redeploy on a finished deploy, which sends that deploy's files again. The audit stanzas are then gone, and OpenBao stops auditing at its next start without any error. The `x_forwarded_for_authorized_addrs` line in the `listener` stanza (below) goes too. The catalog app always sits behind the machine's proxy, so without that line OpenBao sees the proxy's address, not the panel's. If you bound the AppRole to the panel's address in step 3, OpenBao then turns the sign-in down: Check again fails and deploys that read a secret are refused. Put that line back after every deploy as well, whichever way you keep auditing, and restart the app and unseal it. The data volume is kept, so nothing else is lost. Two ways to keep auditing:
    - Add the stanzas again after every deploy, before OpenBao next restarts, then restart the app and unseal it. A device that has been taken out comes back with a new salt, so HMACs in the log from before can't be matched against later ones.
    - Or, instead of the stanzas, enable the devices once through the API, which OpenBao keeps in its own storage, in the data volume, so a replaced config doesn't touch them. Take the two stanzas out of `openbao.hcl` and add `unsafe_allow_api_audit_creation = true`, send OpenBao a SIGHUP (or restart and unseal), and run these with the root token (or one that can manage `sys/audit`), then take the line out again:

        ```sh
        bao audit enable -path=disk file file_path=/openbao/file/audit.log
        bao audit enable -path=stdout file file_path=stdout
        ```

        On OpenBao 2.7.3 these devices were still listed and written to after a restart with the line removed. OpenBao's docs say to turn that option on only while you need it.

    Use one way, not both: with a stanza in the file for a path an API device already has, OpenBao won't unseal.

    After any deploy, restart or unseal, run `bao audit list`. It should show both devices; an empty list means nothing is being recorded. Run Check again on the account under Integrations too: if the AppRole is bound to an address, a failure there can mean the listener line is missing.

- **Two devices, so a write error on one doesn't stop OpenBao.** A request succeeds when at least one device wrote it. If none can, OpenBao answers nothing. This only covers a device that fails with an error: one that hangs (a network one, say) holds every request until it recovers, however many others there are. These two aren't independent of a full or broken disk either, since Docker's default log driver keeps the container's output on the machine's disk. For production make sure the second one doesn't depend on the disk the first is on, for example with a log driver that sends straight off the machine instead of writing there first.
- **A folder that doesn't exist yet breaks start.** OpenBao makes a missing folder for the file without the execute bit, so it can't write into it, and an audit device it can't open stops the server from initialising or unsealing. Keep the file in a folder that exists and is writable, like the volume's root above, or make the folder first.
- **Keep it small.** The file device doesn't rotate itself. Rotate it with `logrotate` and send OpenBao a SIGHUP after each rotation so it opens the new file. Audit logs are sensitive wherever they end up: OpenBao HMACs many strings by default, but paths, identities, addresses and values that aren't strings are readable.
- **Not in the ServerOS policy.** Nothing here needs `sys/audit`, and ServerOS's sign-in shouldn't be able to turn auditing off.

If OpenBao sits behind a proxy, requests are recorded as coming from the proxy unless the listener trusts the proxy's `X-Forwarded-For`. Without that the audit log can't say which machine unwrapped a secret, and an AppRole bound to an address (step 3) is bound to the proxy's. In the `listener` stanza:

```hcl
  # The address OpenBao sees the proxy connect from. It is the remote_address
  # in an audit line from before you set this.
  x_forwarded_for_authorized_addrs = ["172.18.0.1/32"]
```

Make sure the proxy sets that header itself and doesn't pass on one the caller made, or the caller picks its own address.

### Reading the log

ServerOS's `secret.read` activity entry means ServerOS asked OpenBao for a one-time token and handed it to the gateway, or may have when the entry says the gateway didn't confirm it. It is a handoff. It doesn't show the machine unwrapped anything. OpenBao's audit log does. Each file line is JSON, `type` `request` or `response`, and these fields tell you what happened:

| What                                   | Where in the line                                                                                                                                                                       |
| -------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| ServerOS read the secret, wrapped      | a `response` for `request.path` `secret/data/shop`, with `response.wrap_info` (`creation_path`, `ttl`, and the token as an HMAC) and `request.remote_address` the panel's               |
| The machine used the token             | a `request` and a `response` for `request.path` `sys/wrapping/unwrap`, no `error`, `auth.client_token` the same HMAC as `wrap_info.token` above, `request.remote_address` the machine's |
| The machine only looked                | `sys/wrapping/lookup`, which doesn't use the token up                                                                                                                                   |
| Something used it first, or it ran out | `sys/wrapping/unwrap` with `error` `wrapping token is not valid or does not exist`. A failed call carries no `auth`, so tie it to the deploy by time and `remote_address`, not by token |

Tokens are HMACed with the device's own salt, so the same token gives the same value in both lines of one device's log. No unwrap line only means none was seen in the logs you have. It isn't proof the token went unused: a token can be rewrapped into a new one (`sys/wrapping/rewrap`), a device can have missed lines, and OpenBao leaves a few system paths, like health and unseal, out of the log. Taking a device out of the config disables it and throws its salt away, so you can no longer HMAC a value to match it against the old lines.

## 3. A mount, a policy and an AppRole

Run these once with the `bao` command, signed in with the root token (`bao login` asks for it): on any computer with `bao` installed and `BAO_ADDR` set to the address above, or inside the app's container after `export BAO_ADDR=http://127.0.0.1:8200`. That plain HTTP address stays inside the container. OpenBao has no TLS there, and without `BAO_ADDR` the command tries `https://127.0.0.1:8200` and fails.

```sh
# A key-value mount for your secrets, version 2 (it keeps versions).
bao secrets enable -path=secret -version=2 kv

# A policy that reads the secrets apps use, and only those, and only wrapped.
bao policy write serveros - <<'EOF'
# The values. One block per secret, or per folder with a trailing /*.
path "secret/data/shop" {
  capabilities     = ["read"]
  min_wrapping_ttl = "1s"
  max_wrapping_ttl = "180s"
}
path "secret/data/apps/*" {
  capabilities     = ["read"]
  min_wrapping_ttl = "1s"
  max_wrapping_ttl = "180s"
}
# The version numbers, to see when a secret changed. No values here.
path "secret/metadata/shop"   { capabilities = ["read"] }
path "secret/metadata/apps/*" { capabilities = ["read"] }
EOF

# An AppRole with that policy. Its tokens are short-lived and can be given back.
# The secret ID has no use limit, since every check signs in with it, and it
# doesn't run out (see "The secret ID" below for an option that does).
bao auth enable approle
bao write auth/approle/role/serveros \
    token_policies=serveros token_type=service \
    token_ttl=10m token_max_ttl=30m \
    secret_id_num_uses=0

# Optional: a secret ID that runs out after 30 days. Sign-ins then stop on day
# 30 unless you replace it first, and ServerOS gives no warning before (see
# "The secret ID" below for how to replace it).
bao write auth/approle/role/serveros secret_id_ttl=720h

# Only if the panel always calls from the same address (see below).
bao write auth/approle/role/serveros \
    secret_id_bound_cidrs=203.0.113.10/32 token_bound_cidrs=203.0.113.10/32

# The two values to connect with.
bao read -field=role_id auth/approle/role/serveros/role-id
bao write -f -field=secret_id auth/approle/role/serveros/secret-id
```

Don't connect the root token. ServerOS refuses a sign-in with the `root` policy.

What the policy says, and why:

- **Exact paths, not the whole mount.** ServerOS reads the secrets you name and nothing else. Add a block for each secret or folder an app may point at. Anyone who can deploy an app can put any secret the sign-in reads into that app's container, so this list is the real limit. The account's allowed paths in ServerOS are a second check on top of it, not a replacement.
- **`min_wrapping_ttl` makes wrapping a rule.** With a minimum, a plain read is refused with 403. If a proxy strips the `X-Vault-Wrap-TTL` header ServerOS sends, the read fails instead of OpenBao answering with the value.
- **`max_wrapping_ttl` is how long a leaked sign-in could keep a token alive.** ServerOS asks for 180 seconds (3 minutes), so that is the lowest maximum that works. Lower, and every read is a 403 that ServerOS words as "can't read the secret". On OpenBao 2.7.3 on one machine, the wrapped read took about 30 ms, the daemon's lookup 3 ms and its unwrap 14 ms (medians of 30 calls), so OpenBao itself is not what the three minutes pays for: it is the queue, the gateway and the machine.
- **Version numbers in a separate block.** ServerOS reads `secret/metadata/<path>` before each wrapped read, then reads that version (`?version=N`, still the `secret/data/<path>` path) and notes it as the one the app runs with. If that version was deleted or destroyed, the deploy is refused before a token is made for it, and nothing reaches the machine. The metadata read is not wrapped. Don't put values in a secret's custom metadata. On a version 1 mount there is no metadata: put the wrapping rule on `secret/<path>` and drop those blocks.
- **Nothing else in this policy.** No `list` (references name the secret), no write, delete or destroy, and no `sudo`.
- **The `default` policy comes on top.** OpenBao adds it to the role's tokens. On 2.7.3 it lets the sign-in look up, renew and give back its own token, use `sys/wrapping/wrap`, `lookup` and `unwrap`, its own cubbyhole and `sys/tools/hash`, and make a few more self-service calls. None of that reads your secrets, so keeping it is fine. For a sign-in that can do no more than this page lists, set `token_no_default_policy=true` on the role and add a second policy with `read` on `auth/token/lookup-self` and `update` on `auth/token/revoke-self`. Connecting and wrapped reads work the same way.
- **`token_type=service`.** ServerOS gives each sign-in back after use. A batch token can't be revoked, so it would live out its TTL. A wrapping token isn't tied to the sign-in that asked for it, so giving the sign-in back doesn't spoil a token already handed out.
- **In a namespace** (the namespace field when connecting), make the mount, policy and AppRole inside that namespace.

### The secret ID

ServerOS signs in with the secret ID whenever it connects, checks again and deploys an app that reads a secret. It is the one long-lived credential, so:

- **Optionally, let it expire.** Without `secret_id_ttl` it works until you destroy it. `secret_id_ttl=720h` limits a leaked one to 30 days, but on day 30 sign-ins stop: Check again says the IDs were turned down and deploys that read a secret are refused, with no warning from ServerOS first. Only set it if you will replace the secret ID before then, as below, and note the date.
- **Bind it to the panel's address.** With `secret_id_bound_cidrs` and `token_bound_cidrs`, a stolen secret ID or token is useless from anywhere else. They are matched against the address OpenBao sees, so behind a proxy that needs the `X-Forwarded-For` setting from step 2, which a catalog deploy removes (see the first note there). Leave them out when the panel's outbound address changes.
- **Hand it over wrapped.** `bao write -wrap-ttl=5m -f auth/approle/role/serveros/secret-id` gives a one-time token; `bao unwrap <token>` shows the secret ID once, to whoever pastes it into ServerOS.
- **Replace it** by connecting a second account, since an account's page can't change its secret ID. The one exception is an account still at an `http://` address: moving it to HTTPS (above) takes the secret ID again and keeps its allowed paths. Otherwise, make the new secret ID first and write down the old account's allowed paths. Then, at a quiet moment: connect again with the new ID, set the same allowed paths on the new account, and disconnect the old one. While two accounts have the same mount, deploys that read a secret are refused, and the new account allows any path until you set its list. Deploy an app to check, and only then destroy the old secret ID by its accessor: `bao list auth/approle/role/serveros/secret-id` lists the accessors, `bao write auth/approle/role/serveros/secret-id-accessor/lookup secret_id_accessor=<accessor>` shows when each was made, and `bao write auth/approle/role/serveros/secret-id-accessor/destroy secret_id_accessor=<accessor>` destroys it.

## 4. Connect it

Under Integrations, choose OpenBao and fill in:

- **OpenBao address**: `https://<your domain>`
- **AppRole role ID** and **secret ID**: the two values from step 3
- **Secrets mount**: `secret`

ServerOS signs in, checks it can see the mount, and gives the sign-in's token back. From then on the account's page shows the version, the policies and whether it still connects.

## 5. Revoke the root token

OpenBao advises revoking the root token before you run in production, since it can do anything. First make another way in, or you are left with no administrator: the AppRole above can only read, and unseal keys alone can't make a new root token. `bao operator generate-root` asks for a signed-in token as well as the keys (the older unauthenticated endpoint is off by default).

Still signed in as root, make an admin user. This policy is nearly as powerful as root, so use a long password, and narrow it later if you like:

```sh
bao policy write admin - <<'EOF'
path "*" {
  capabilities = ["create", "read", "update", "patch", "delete", "list", "sudo"]
}
EOF

bao auth enable userpass
stty -echo; printf 'Password for ops: '; read -r OPS_PASSWORD; stty echo; echo
printf %s "$OPS_PASSWORD" | bao write auth/userpass/users/ops token_policies=admin token_ttl=1h password=-
unset OPS_PASSWORD
```

Sign in as that user and check it can do admin work, before you give up the root token:

```sh
bao login -method=userpass username=ops
bao policy read serveros
```

Make the admin with `userpass` or another auth method like this, not as a token made with the root token: that token is root's child and is revoked with it. Then sign in with the root token again and revoke it:

```sh
bao login            # the root token
bao token revoke -self
```

Keep the unseal keys. If you ever need root again, sign in as the admin and run `bao operator generate-root`: it takes that sign-in and enough unseal keys (`-generate-otp`, then `-init`, then once per key, then `-decode`; `bao operator generate-root -help` has each step). Revoke that root token when you're done.

## Good to know

- The catalog app keeps its data in a Docker volume. Back the app up like any other, and keep the unseal keys apart from the backup.
- One node suits a small setup. For several nodes or automatic unsealing, run OpenBao yourself and connect that one: an account doesn't care where its OpenBao runs.
- **With several nodes, the address has to reach the active node.** A standby that can't forward a request to the active node answers with a redirect (307) to its `api_addr`. ServerOS never follows redirects, because it only talks to the address it checked, so the call fails. Keep request forwarding working between the nodes (it is on by default), or put a load balancer in front that sends to the active node by its health check (`sys/health` answers 200 only there). Check again lets a standby through the health check, but it then signs in and looks at the mount, so a standby that redirects those fails it. A check that passes reads no secret and says nothing about how the next call is forwarded or routed, so an account can say "connected" and a deploy still fail.
- **Namespaces.** The path ServerOS checks on a one-time token is relative to the account's namespace, like `secret/data/shop`, never with the namespace in front. The same mount and secret name in two namespaces give the same path, so the check can't tell them apart. Where that matters, run a separate OpenBao per team instead of one namespace each.
