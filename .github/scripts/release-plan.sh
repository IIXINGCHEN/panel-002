#!/usr/bin/env bash
# Decides whether main is worth a release, which version it is, and writes its
# notes. Used by .github/workflows/release.yml.
#
# A release is named for the day it's cut, in UTC and without leading zeros:
# 2026.12.15. Another one the same day adds a count: 2026.12.15.1, 2026.12.15.2.
# Older releases were numbered 1.0.0 to 4.1.0; a date sorts after all of them.
#
#   REPO      owner/name
#   REF_NAME  the branch the workflow runs on
#   GH_TOKEN  a token that can read the repository and its checks
set -euo pipefail

out="${GITHUB_OUTPUT:-/dev/stdout}"
summary="${GITHUB_STEP_SUMMARY:-/dev/stdout}"
notes="${RUNNER_TEMP:-/tmp}/notes.md"
sha="${GITHUB_SHA:-$(git rev-parse HEAD)}"

skip() {
    echo "$1" | tee -a "$summary"
    echo "release=false" >> "$out"
    exit 0
}

if [ "${REF_NAME:-main}" != "main" ]; then
    echo "::error::Releases are cut from main, not ${REF_NAME}."
    exit 1
fi

tags="$(git tag --list 'v[0-9]*' --sort=-v:refname | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+(\.[0-9]+)?$' || true)"
previous="$(sed -n 1p <<< "$tags")"
if [ -z "$previous" ]; then
    echo "::error::No release tag to count up from."
    exit 1
fi

# A tag with no release is a release that stopped halfway, after the tag and
# before the image or the notes. Finish that one instead of starting another.
version=""
if ! gh release view "$previous" --repo "$REPO" > /dev/null 2>&1; then
    version="${previous#v}"
    sha="$(git rev-list -n 1 "$previous")"
    previous="$(sed -n 2p <<< "$tags")"
    echo "v$version was tagged and never published. Finishing it."
fi
if ! git merge-base --is-ancestor "$previous" "$sha"; then
    echo "::error::$previous isn't part of main's history."
    exit 1
fi

# Only what a running panel is made of counts as something to release.
panel=(. ':(exclude).github' ':(exclude)tests' ':(exclude)docs' ':(exclude,glob)**/*.md')
if [ -z "$version" ] && git diff --quiet "$previous" "$sha" -- "${panel[@]}"; then
    skip "Nothing a panel would run has changed since $previous."
fi

ci="$(gh api "repos/$REPO/commits/$sha/check-runs?check_name=ci-ok&per_page=100" --jq '[.check_runs[].conclusion] | if length == 0 then "missing" elif all(. == "success") then "success" else "failed" end')"
if [ "$ci" != "success" ]; then
    echo "::error::CI on main (${sha:0:7}) is $ci, so nothing was released. Run this again once it's green."
    exit 1
fi

if [ -z "$version" ]; then
    today="$(date -u '+%Y.%-m.%-d')"
    version="$today"
    if git rev-parse -q --verify "refs/tags/v$today" > /dev/null; then
        count="$(git tag --list "v$today.*" | sed "s/^v$today\.//" | { grep -E '^[0-9]+$' || true; } | sort -n | tail -n 1)"
        version="$today.$(( ${count:-0} + 1 ))"
    fi
fi

changes=""
dependencies=""
while IFS=$'\t' read -r commit subject login; do
    [ -n "$subject" ] || continue
    # Leave out commits that only touched the repository's own workings.
    if git diff --quiet "$commit^" "$commit" -- "${panel[@]}" 2> /dev/null; then
        continue
    fi
    case "$login" in
        'dependabot[bot]') dependencies+="- $subject"$'\n' ;;
        '') changes+="- $subject"$'\n' ;;
        *) changes+="- $subject, by @$login"$'\n' ;;
    esac
done < <(gh api "repos/$REPO/compare/$previous...$sha" --paginate --jq '.commits[] | [.sha, (.commit.message | split("\n")[0]), (.author.login // "")] | @tsv')

{
    if [ -n "$changes" ]; then
        printf '## Changes\n\n%s\n' "$changes"
    fi
    if [ -n "$dependencies" ]; then
        printf '## Dependencies\n\n%s\n' "$dependencies"
    fi
    cat << UPGRADING
## Upgrading

Click Update in Settings › General, or run this on the server:

\`\`\`sh
serveros-panel upgrade
\`\`\`

Everything in this release: https://github.com/$REPO/compare/$previous...v$version
UPGRADING
} > "$notes"

{
    echo "release=true"
    echo "version=$version"
    echo "sha=$sha"
} >> "$out"
{
    echo "### v$version, after $previous"
    echo
    cat "$notes"
} >> "$summary"
