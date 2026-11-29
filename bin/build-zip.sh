#!/usr/bin/env bash
#
# Build the distributable plugin zip.
#
# Copies the plugin into build/revisions-digest, leaving out everything listed
# in .distignore, then zips it to build/revisions-digest.zip. The wordpress.org
# deploy action applies .distignore with the same rsync flags, so the zip holds
# exactly what a release ships.

set -euo pipefail

SLUG="revisions-digest"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_DIR="$ROOT/build"

for tool in rsync zip; do
	if ! command -v "$tool" > /dev/null 2>&1; then
		echo "Error: $tool is required to build the plugin zip." >&2
		exit 1
	fi
done

rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR/$SLUG"

rsync -rc --exclude-from="$ROOT/.distignore" "$ROOT/" "$BUILD_DIR/$SLUG/"

( cd "$BUILD_DIR" && zip -rqX "$SLUG.zip" "$SLUG" )

echo "Built $BUILD_DIR/$SLUG.zip:"
unzip -Z1 "$BUILD_DIR/$SLUG.zip"
