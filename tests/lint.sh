#!/bin/bash
# php -l on every PHP file, with the oldest PHP the plugin supports (7.4) and a current one (8.4), then the unit tests
# (unit.php) on both. Needs Docker; images come from mirror.gcr.io.
#
#   bash tests/lint.sh [7.4]
#
# The containers are started with --rm and named vb-lint-74 and -84: nothing is left behind.
set -euo pipefail

HERE="$(cd "$(dirname "$0")/.." && pwd -P)"
status=0
for v in ${@:-7.4 8.4}; do
  name="vb-lint-${v/./}"
  echo "== PHP $v"
  if ! docker run --rm --name "$name" -v "$HERE:/src:ro" -w /src "mirror.gcr.io/library/php:$v-cli" \
      sh -c 'php -v | head -1; status=0; for f in $(find . -name "*.php" | sort); do php -l "$f" || status=1; done; [ $status = 0 ] && php -d error_reporting=-1 -d display_errors=1 tests/unit.php || exit 1'; then
    status=1
  fi
done
exit $status
