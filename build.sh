#!/bin/bash
# Builds archive/unraid.matrix-<version>-noarch-1.txz from src/ + the theme files,
# and writes the version and MD5 into unraid.matrix.plg.
#
#   ./build.sh               # version = today's date, e.g. 2026.12.13
#   ./build.sh 2026.12.13a   # second release on the same day
#
# Then add a ###<version> entry to <CHANGES> in the .plg and commit archive/ + the .plg.
set -euo pipefail
cd "$(dirname "$0")"

NAME=unraid.matrix
VERSION=${1:-$(date +%Y.%m.%d)}
PLUGDIR=usr/local/emhttp/plugins/$NAME
PKG=archive/$NAME-$VERSION-noarch-1.txz

STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/$PLUGDIR/themes"
cp -r "src/$PLUGDIR/." "$STAGE/$PLUGDIR/"
cp ./*_login.php "$STAGE/$PLUGDIR/themes/"
find "$STAGE/$PLUGDIR" -type d -exec chmod 755 {} +
find "$STAGE/$PLUGDIR" -type f -exec chmod 644 {} +
chmod 755 "$STAGE/$PLUGDIR/scripts/"*

for f in "$STAGE/$PLUGDIR"/scripts/*.php "$STAGE/$PLUGDIR"/include/*.php "$STAGE/$PLUGDIR"/preview.php; do
  php -l "$f" >/dev/null
done

mkdir -p archive
# Only the plugin's own folder goes in the package, so installing it never touches the
# permissions of system folders like /usr/local/emhttp.
tar --owner=0 --group=0 --sort=name -C "$STAGE" -cJf "$PKG" "$PLUGDIR"
MD5=$(md5sum "$PKG" | cut -d' ' -f1)

sed -i -E \
  -e "s|(<!ENTITY version +\")[^\"]*|\1$VERSION|" \
  -e "s|(<!ENTITY md5 +\")[^\"]*|\1$MD5|" \
  $NAME.plg

echo "Built $PKG"
echo "  version $VERSION"
echo "  md5     $MD5"
