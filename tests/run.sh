#!/bin/bash
# Runs the whole test suite. Needs php (CLI) and, for the browser tests, python3 + playwright.
#   bash tests/run.sh           # everything
#   bash tests/run.sh --no-ui   # skip the browser tests
set -uo pipefail
TESTS=$(cd "$(dirname "$0")" && pwd)
[ -f "$TESTS/.unraid/.login.php" ] || bash "$TESTS/fetch-unraid.sh"
WORK=$(mktemp -d)
FAILS=0

UM_ROOT=$WORK/apply bash "$TESTS/test_apply.sh" || FAILS=$((FAILS+1))

if [ "${1:-}" != "--no-ui" ]; then
  echo
  export UM_ROOT=$WORK/ui UM_PORT=${UM_PORT:-8899}
  bash "$TESTS/setup-root.sh" --serve
  python3 "$TESTS/test_ui.py" ${UM_SHOTS:+--shots "$UM_SHOTS"} || FAILS=$((FAILS+1))
  # (PHP start-up noise like "in Unknown on line 0" is the runner's own config, not ours)
  if grep -E "PHP (Warning|Fatal|Parse|Notice|Deprecated)" "$UM_ROOT/php-server.log" | grep -v "in Unknown on line 0"; then
    echo "FAIL PHP warnings while serving pages (above)"; FAILS=$((FAILS+1))
  else
    echo "PASS no PHP warnings while serving pages"
  fi
  pkill -f "php.*-S 127.0.0.1:$UM_PORT" 2>/dev/null || true
fi

echo
[ $FAILS -eq 0 ] && echo "ALL TESTS PASSED" || echo "$FAILS test file(s) failed"
exit $FAILS
