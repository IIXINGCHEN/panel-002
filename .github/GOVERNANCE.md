# Governance

The ServerOS panel is run by ServerOS Cloud Ltd, the company that makes ServerOS. We build it in the open and welcome contributions, and the maintainers below make the final calls.

## Maintainers

| Name  | GitHub                                             | Role       |
| ----- | -------------------------------------------------- | ---------- |
| Dylan | [@liamdevss](https://github.com/liamdevss)         | Co-founder |
| Harry | [@HarryServerOS](https://github.com/HarryServerOS) | CTO        |

Maintainers are listed in [CODEOWNERS](CODEOWNERS) through the `serveroshq/maintainers` team, and one of them reviews every change.

## Trusted contributors

People whose work the maintainers know well are listed in [TRUSTED](TRUSTED). Their pull requests, and the ones they approve, go to a maintainer ready to merge, except for the paths in [MAINTAINER_PATHS](MAINTAINER_PATHS), which a maintainer always reads. Being listed gives no access to the repository: only maintainers merge. The maintainers add and remove people, and a pull request that changes either file needs a maintainer's approval like any other change under `.github/`.

## How decisions get made

- Day-to-day changes: a maintainer reviews and merges.
- Bigger changes (new features, breaking changes, new dependencies, anything about security or licensing): discussed in an issue or discussion first. The maintainers decide, and say why.
- What goes in the open source panel and what goes in paid editions is decided by ServerOS Cloud Ltd.

## Releases

Self-hosted panels update from the latest release. The Release workflow cuts one every day that main has changes a panel would run and its CI has passed: it tags the commit, builds the image, then publishes the release with notes made from the commit subjects. Each release is named for the day it's cut, in UTC: 2026.12.15, and 2026.12.15.1 for a second one that day. Releases before 15 December 2026 were numbered 1.0.0 to 4.1.0. A maintainer can run the workflow by hand for a fix that shouldn't wait, and edit the notes afterwards.

## Becoming a maintainer

People who make steady, high-quality contributions and help others in issues and reviews may be asked to join. Maintainers need two-factor authentication on GitHub and agree to follow [SECURITY.md](SECURITY.md) for anything security-related.

## Changing these rules

Changes to this file, the license, the CLA or the policies go through a pull request that a maintainer approves.
