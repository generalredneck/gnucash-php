#!/usr/bin/env bash
# Regenerate tests/Fixtures/small.{gnucash,golden.json} using piecash in a throwaway container.
set -euo pipefail
cd "$(dirname "$0")/../.."
docker build -q -t gnucash-php-oracle tools/oracle >/dev/null
docker run --rm -e PYTHONWARNINGS=ignore -u "$(id -u):$(id -g)" \
  -v "$PWD/tools/oracle:/oracle:ro" -v "$PWD/tests/Fixtures:/out" \
  gnucash-php-oracle python /oracle/generate.py /out/small.gnucash /out/small.golden.json
docker run --rm -e PYTHONWARNINGS=ignore -u "$(id -u):$(id -g)" \
  -v "$PWD/tools/oracle:/oracle:ro" -v "$PWD/tests/Fixtures:/out" \
  gnucash-php-oracle python /oracle/generate_reports.py /out/reports.gnucash /out/reports.golden.json
