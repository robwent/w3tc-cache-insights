#!/usr/bin/env bash
#
# Build a distributable plugin zip: runtime files only, top-level
# w3tc-cache-insights/ folder so WP's plugin uploader installs it cleanly.
# Output lands next to the plugin dir: wp-content/plugins/w3tc-cache-insights-<version>.zip
#
# The zip name is the release contract: the in-plugin GitHub updater
# (includes/class-github-updater.php) looks for exactly this asset name on
# the release whose tag matches the plugin version.
#
# Usage: bin/build.sh   (from anywhere; paths resolve from the script location)

set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="w3tc-cache-insights"
VERSION="$(sed -n 's/^ \* Version: *\([0-9][0-9a-zA-Z.-]*\)\r*$/\1/p' "$PLUGIN_DIR/$SLUG.php")"

if [[ -z "$VERSION" ]]; then
    echo "Could not read the Version header from $SLUG.php" >&2
    exit 1
fi

CONST_VERSION="$(sed -n "s/^define( 'W3TCCI_VERSION', '\([^']*\)' );\r*$/\1/p" "$PLUGIN_DIR/$SLUG.php")"
if [[ "$CONST_VERSION" != "$VERSION" ]]; then
    echo "Version header ($VERSION) and W3TCCI_VERSION constant ($CONST_VERSION) disagree — fix before building" >&2
    exit 1
fi

OUT_ZIP="$(dirname "$PLUGIN_DIR")/$SLUG-$VERSION.zip"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

echo "Staging $SLUG $VERSION ..."
rsync -a "$PLUGIN_DIR/" "$STAGE/$SLUG/" \
    --exclude '.git/' \
    --exclude '.github/' \
    --exclude 'bin/' \
    --exclude '.gitignore' \
    --exclude '.gitattributes'

echo "Zipping ..."
rm -f "$OUT_ZIP"
php -r '
    [$stage, $out] = [$argv[1], $argv[2]];
    $zip = new ZipArchive();
    if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Cannot create $out\n");
        exit(1);
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        if ($file->isFile()) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($stage) + 1));
        }
    }
    $zip->close();
' "$STAGE" "$OUT_ZIP"

SIZE="$(du -h "$OUT_ZIP" | cut -f1)"
echo "Built $OUT_ZIP ($SIZE)"
