#!/usr/bin/env bash
#
# Build a release zip for MakeItSo.
# The zip contains a self-contained makeitso/ directory with vendor/ included,
# ready to upload to WordPress via Plugins > Add New > Upload.
#
# Usage:
#   ./build-release.sh          # outputs makeitso.zip
#   ./build-release.sh 1.2.0    # outputs makeitso-1.2.0.zip

set -euo pipefail

PLUGIN_SLUG="makeitso"
VERSION="${1:-}"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
BUILD_DIR="$(mktemp -d)"
DEST="${BUILD_DIR}/${PLUGIN_SLUG}"

echo "==> Copying plugin files..."
mkdir -p "${DEST}"

# Copy everything except dev/build artifacts.
rsync -a \
    --exclude='.git' \
    --exclude='.gitignore' \
    --exclude='node_modules' \
    --exclude='build-release.sh' \
    --exclude='.github' \
    --exclude='*.zip' \
    --exclude='vendor' \
    "${SCRIPT_DIR}/" "${DEST}/"

echo "==> Installing composer dependencies (production only)..."
composer install \
    --working-dir="${DEST}" \
    --no-dev \
    --optimize-autoloader \
    --no-interaction \
    --prefer-dist \
    --quiet

# Remove composer dev files that aren't needed in the release.
rm -f "${DEST}/composer.lock"

echo "==> Creating zip..."
if [ -n "${VERSION}" ]; then
    ZIP_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
else
    ZIP_NAME="${PLUGIN_SLUG}.zip"
fi

ZIP_PATH="${SCRIPT_DIR}/${ZIP_NAME}"
(cd "${BUILD_DIR}" && zip -qr "${ZIP_PATH}" "${PLUGIN_SLUG}/")

echo "==> Cleaning up..."
rm -rf "${BUILD_DIR}"

echo ""
echo "Done: ${ZIP_PATH}"
echo "Size: $(du -h "${ZIP_PATH}" | cut -f1)"
