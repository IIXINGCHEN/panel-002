# Licensing

ServerOS is open core. The panel in this repo is open source. Some paid features aren't in this repo at all.

## The panel: AGPL-3.0

Everything in this repo is licensed under the [GNU Affero General Public License v3.0](../LICENSE), unless a file says otherwise.

In plain words (the license text is what counts):

- You can run the panel for yourself, your team or your company, for free, on as many servers as you like.
- You can read, change and share the code.
- If you change the panel and let other people use your changed version over a network, for example as a hosted service, you have to offer them the source code of your changes under the AGPL too.
- Code you copy from this repo into another program brings the AGPL with it.

## A ServerOS license, for teams who run it themselves

A ServerOS license, from £199 a year, gets your team priority email support (answered within a working day) and a private Slack channel with us. You can buy one on [serveros.com](https://serveros.com/settings/licenses).

It also turns on a few paid features, which live in a separate commercial package, `serveroshq/panel-ee`, in a private repo. That package isn't open source and isn't covered by the AGPL.

- **The official image** (`ghcr.io/serveroshq/panel`) contains the panel from this repo plus panel-ee, under panel-ee's own license (its `LICENSE` file is in the image, in `vendor/serveroshq/panel-ee`). The paid features stay off until a workspace adds a valid ServerOS license key. Without a key, the official image works exactly like the community edition.
- **Building from this repo** gives you the community edition: AGPL-3.0 only, with no paid code at all. The open source panel works fully without panel-ee.

## Commercial use

The AGPL lets anyone run ServerOS for free, at any size and for any purpose, as long as they follow it. That doesn't change.

We do ask one thing of bigger companies. If your company makes more than $500,000 a year and ServerOS is part of how you make money, for example you build it into your product, sell or host it for your customers, put your own brand on it, or would rather not meet the AGPL's terms, please talk to us about a commercial license. It's priced by quote, covers the panel and the [daemon](https://github.com/serveroshq/daemon), and comes with a ServerOS license key at no extra cost. Email [dylan@serveros.com](mailto:dylan@serveros.com).

This is a request, not a condition of the AGPL. You're always free to use ServerOS under the AGPL instead.

## Startup programme

If your company makes less than $500,000 a year and needs a commercial license, for example to ship a changed panel without publishing your changes, you can have one for free. Email [dylan@serveros.com](mailto:dylan@serveros.com) with a line or two about what you're building.

## Credit, if you'd like to give it

Nothing in any of our licenses asks you to credit us. If you'd like to, you can show a "Powered by ServerOS" badge, or let us put your logo on our customers page, and we'll take money off your commercial license or your ServerOS license. Email us first, so we can send you the badge and agree the discount. See [TRADEMARKS.md](TRADEMARKS.md) for how to use it.

## ServerOS Cloud

ServerOS Cloud, the servers we run for you on [serveros.com](https://serveros.com), is a hosted service. Using it is covered by our [terms](https://serveros.com/terms), not by the AGPL.

## The daemon

The daemon that runs on your machines, [serverosd](https://github.com/serveroshq/daemon), has its own repo and is under the [AGPL-3.0](https://github.com/serveroshq/daemon/blob/main/LICENSE) too. Everything above about commercial use, the startup programme and credit applies to it as well.

## Contributions

Contributions to this repo are made under our [Contributor License Agreement](CLA.md). It lets ServerOS Cloud Ltd ship your contribution in the open source panel and in our paid editions, and offer it under a commercial license, while you keep the copyright in your work.

## Trademarks

The AGPL covers the code, not the ServerOS name or logo. See [TRADEMARKS.md](TRADEMARKS.md).
