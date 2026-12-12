#!/usr/bin/env bash
# Independent verification of the PHP writer. Works on COPIES under storage/gnucash/verify/.
#   tools/verify/run.sh            fixture scenario, verified by piecash
#   tools/verify/run.sh --real     same writes against a copy of storage/gnucash/book.gnucash,
#                                  verified for GnuCash storage-type conformance
set -euo pipefail
cd "$(dirname "$0")/../.."
V=storage/gnucash/verify
rm -rf "$V"; mkdir -p "$V"
ORACLE=gnucash-php-oracle
docker build -q -t $ORACLE tools/oracle >/dev/null

if [[ "${1:-}" == "--real" ]]; then
  MODE=real; SRC=storage/gnucash/book.gnucash
else
  MODE=fixture; SRC=tests/Fixtures/small.gnucash
fi
cp "$SRC" $V/work.gnucash; cp "$SRC" $V/pristine.gnucash
# a copy of a real book may carry a stale lock; the scenario needs a free book (copy only!)
sqlite3 $V/work.gnucash "delete from gnclock;"; sqlite3 $V/pristine.gnucash "delete from gnclock;"

docker compose run --rm --no-deps app php tools/verify/write_scenario.php $V/work.gnucash $MODE $V/meta.json 2>&1 | grep -v Container
docker run --rm -e PYTHONWARNINGS=ignore -u "$(id -u):$(id -g)" \
  -v "$PWD/$V:/v:ro" -v "$PWD/tests/Fixtures:/fixtures:ro" -v "$PWD/tools/verify:/tools:ro" $ORACLE \
  python /tools/verify_writes.py $MODE /v/work.gnucash /v/pristine.gnucash /v/meta.json
