#!/usr/bin/env bash
# Fast local contract checks that do not require a running Joomla Docker lab.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

php "${ROOT_DIR}/docker/test-client-panel.php"
php "${ROOT_DIR}/docker/test-delegated-reads.php"
php "${ROOT_DIR}/docker/test-editorial-copies.php"
php "${ROOT_DIR}/docker/test-browser-style.php"
php "${ROOT_DIR}/docker/test-seo.php"
php "${ROOT_DIR}/docker/test-gsc.php"
php "${ROOT_DIR}/docker/test-mcp-schema.php"
php "${ROOT_DIR}/docker/test-mcp-handler.php"
php "${ROOT_DIR}/docker/test-maxcache.php"
php "${ROOT_DIR}/docker/test-guarded-write-schemas.php"
php "${ROOT_DIR}/docker/test-mcp-path-normalizer.php"
php "${ROOT_DIR}/docker/test-tool-registry-resilience.php"
php "${ROOT_DIR}/docker/test-file-read-denylist.php"
php "${ROOT_DIR}/docker/test-sandbox-execute-php-contract.php"
php "${ROOT_DIR}/docker/test-yootheme-summary.php"
php "${ROOT_DIR}/docker/test-yootheme-processor.php"
php "${ROOT_DIR}/docker/test-translation-editorial.php"
php "${ROOT_DIR}/docker/test-joomla-translation.php"
php "${ROOT_DIR}/docker/test-translation-links.php"
php "${ROOT_DIR}/docker/test-wpml-permalink.php"
php "${ROOT_DIR}/docker/test-translation-renderer-context.php"
php "${ROOT_DIR}/docker/test-yootheme-elements.php"
php "${ROOT_DIR}/docker/test-yootheme-read-modes.php"
php "${ROOT_DIR}/docker/test-yootheme-source-batch.php"

find "${ROOT_DIR}/packages/mirasai-joomla" -name '*.php' -print0 \
  | xargs -0 -n 1 php -l >/dev/null

echo "Local contract checks passed."
