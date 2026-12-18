#!/usr/bin/env bash

set -euo pipefail

export LC_ALL=C
export TZ=UTC

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$ROOT"

PLUGIN_VERSION=$(awk -F': +' '/^[[:space:]]*\* Version:/{ print $2; exit }' eseq-midi-converter.php)
CONSTANT_VERSION=$(sed -n "s/^define( 'APS_EMC_VERSION', '\([^']*\)' );$/\1/p" eseq-midi-converter.php)
STABLE_VERSION=$(awk -F': +' '/^Stable tag:/{ print $2; exit }' readme.txt)

if [[ -z "$PLUGIN_VERSION" || "$PLUGIN_VERSION" != "$CONSTANT_VERSION" || "$PLUGIN_VERSION" != "$STABLE_VERSION" ]]; then
	echo "Version mismatch: header=${PLUGIN_VERSION:-missing}, constant=${CONSTANT_VERSION:-missing}, stable=${STABLE_VERSION:-missing}" >&2
	exit 1
fi

php tests/test-converter.php
php tests/test-wordpress-integration.php
for test in tests/test-*.js; do node "$test"; done
find . -name '*.php' -not -path './dist/*' -print0 | xargs -0 -n1 php -l
for script in assets/js/*.js; do node --check "$script"; done

STAGE=$(mktemp -d "${TMPDIR:-/tmp}/eseq-midi-converter-release.XXXXXX")
cleanup() {
	rm -rf "$STAGE"
}
trap cleanup EXIT

PACKAGE_DIR="$STAGE/eseq-midi-converter"
ARCHIVE="dist/eseq-midi-converter-${PLUGIN_VERSION}.zip"
mkdir -p "$PACKAGE_DIR" dist

rsync -a --exclude-from=.distignore ./ "$PACKAGE_DIR/"
find "$PACKAGE_DIR" -type d -exec chmod 0755 {} +
find "$PACKAGE_DIR" -type f -exec chmod 0644 {} +

if GIT_EPOCH=$(git log -1 --format=%ct 2>/dev/null); then
	SOURCE_DATE_EPOCH=${SOURCE_DATE_EPOCH:-$GIT_EPOCH}
else
	SOURCE_DATE_EPOCH=${SOURCE_DATE_EPOCH:-$(date +%s)}
fi
find "$PACKAGE_DIR" -exec touch -d "@${SOURCE_DATE_EPOCH}" {} +

(
	cd "$STAGE"
	find eseq-midi-converter -type f -print | sort | zip -X -q package.zip -@
)
mv "$STAGE/package.zip" "$ARCHIVE"

unzip -t "$ARCHIVE"
ARCHIVE_LIST="$STAGE/archive-files.txt"
unzip -Z1 "$ARCHIVE" > "$ARCHIVE_LIST"
if grep -Eq '(^|/)(tests|docs|scripts|dist|\.github)(/|$)|(^|/)(README\.md|CHANGELOG\.md|CONTRIBUTING\.md|SECURITY\.md|\.distignore|\.gitignore|\.gitattributes)$' "$ARCHIVE_LIST"; then
	echo 'Development-only file found in release archive.' >&2
	exit 1
fi
for required_file in \
	LICENSE \
	NOTICE \
	assets/css/converter.css \
	assets/js/converter.js \
	assets/js/disklav-package.js \
	assets/js/disk-images.js \
	assets/js/performance.js \
	assets/js/review.js \
	eseq-midi-converter.php \
	includes/class-aps-emc-conversion-exception.php \
	includes/class-aps-emc-converter.php \
	includes/class-aps-emc-plugin.php \
	includes/class-aps-emc-request-handler.php \
	languages/eseq-midi-converter.pot \
	readme.txt; do
	if ! grep -Fxq "eseq-midi-converter/$required_file" "$ARCHIVE_LIST"; then
		echo "Required runtime file missing from release archive: $required_file" >&2
		exit 1
	fi
done

(
	cd dist
	sha256sum "$(basename "$ARCHIVE")" > SHA256SUMS
)

echo "Built $ARCHIVE"
cat dist/SHA256SUMS
