#!/usr/bin/env bash
# Sends the plugin and its listing images to wordpress.org.
#
#   .github/publish.sh preview    Show what would change. Sends nothing.
#   .github/publish.sh publish    Send it. Needs SVN_PASSWORD to be set.
#
# If the version is already on wordpress.org, only the listing images are sent.
set -euo pipefail

mode="${1:-preview}"
slug="we-are-pixelate-hidden-user-check"
user="wearepixelate"
url="${SVN_URL:-https://plugins.svn.wordpress.org/$slug}"
root="$(cd "$(dirname "$0")/.." && pwd)"
plugin="$root/$slug"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

fail() { echo "Stopped: $1" >&2; exit 1; }

[[ "$mode" == "preview" || "$mode" == "publish" ]] || fail "use 'preview' or 'publish'."

version="$(sed -n 's/^ \* Version: *//p' "$plugin/$slug.php" | tr -d '[:space:]')"
stable="$(sed -n 's/^Stable tag: *//p' "$plugin/readme.txt" | tr -d '[:space:]')"
constant="$(sed -n "s/^const PXUC_VERSION = '\(.*\)';/\1/p" "$plugin/$slug.php")"
[[ "$version" =~ ^[0-9]+(\.[0-9]+)+$ ]] || fail "couldn't read the version number."
[[ "$version" == "$stable" && "$version" == "$constant" ]] \
	|| fail "version numbers don't match: header $version, PXUC_VERSION $constant, readme.txt $stable."
grep -q "^= $version =" "$plugin/readme.txt" || fail "readme.txt has no changelog entry for $version."

svn checkout --quiet --non-interactive "$url" "$work/svn"
cd "$work/svn"
mkdir -p trunk tags assets

rsync -a --delete --exclude='.DS_Store' --exclude='.svn' "$root/.wordpress-org/" assets/
if [[ -d "tags/$version" ]]; then
	echo "Version $version is already on wordpress.org, so only the listing images are checked."
else
	rsync -a --delete --exclude='.DS_Store' --exclude='.svn' "$plugin/" trunk/
fi

svn add --quiet --force trunk tags assets
svn status | sed -n 's/^! *//p' | while IFS= read -r gone; do svn delete --quiet "$gone@"; done
find assets -name '*.png' -exec svn propset --quiet svn:mime-type image/png {} +
if [[ ! -d "tags/$version" ]]; then
	svn copy --quiet trunk "tags/$version"
fi

changes="$(svn status)"
if [[ -z "$changes" ]]; then
	echo "Nothing to send. wordpress.org is already up to date."
	exit 0
fi
echo "Version $version. Changes for wordpress.org:"
echo "$changes"

if [[ "$mode" == "preview" ]]; then
	echo "Preview only. Nothing was sent."
	exit 0
fi

[[ -n "${SVN_PASSWORD:-}" ]] || fail "SVN_PASSWORD isn't set."
printf '%s' "$SVN_PASSWORD" | svn commit --non-interactive --no-auth-cache \
	--username "$user" --password-from-stdin -m "Version $version"
echo "Sent. The page is at https://wordpress.org/plugins/$slug/"
