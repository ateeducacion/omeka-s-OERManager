#!/bin/sh
# TASK-053/054/055 runs of 2026-12-10 (full evaluation set, 54 REA). Read only: `propose`, never `apply`.
# Paid: each blind 54x3 run costs about $0.80 on OpenRouter. Run from the repository root, with the
# module mounted in the container at $MOD and the stored settings listed in ../README.md.
# Usage: run-elpx.sh truth|baseline|after-054|fair|guided  [OUT_DIR]
set -eu
C=${CONTAINER:-omeka-s-moduletemplate-omekas-1}
MOD=/var/www/html/volume/modules/OERManager
H=$MOD/test/container/evaluation-set.php
OUT=${2:-.}
run() { docker exec "$C" php "$H" "$@"; }
case "${1:-}" in
  truth)     # commit 9271aea; free, no LLM call
    run --no-llm --out=/tmp/oer-eval-truth.json ;;
  baseline)  # commit 9271aea (src identical to main 92c9d3c); leaks the declared codes (lomloe table)
    run --runs=3 --label="elpx baseline 2026-12 (main, blind)" --out=/tmp/oer-eval-baseline.json ;;
  after-054) # commit 8d57270
    run --runs=3 --label="elpx after TASK-054 2026-12 (blind)" --out=/tmp/oer-eval-054.json ;;
  fair)      # commit 8d57270 with ONLY src/Service/Content/ContentExtractor.php replaced by
             # main's (92c9d3c) plus scripts/fair-baseline-extractor.patch; restore it afterwards
    git show 92c9d3c:src/Service/Content/ContentExtractor.php > src/Service/Content/ContentExtractor.php
    patch -p1 < docs/evaluations/2026-12-10/scripts/fair-baseline-extractor.patch
    run --runs=3 --label="elpx fair baseline: main extractor without the lomloe table (blind)" \
      --out=/tmp/oer-eval-fair.json || true
    git checkout -- src/Service/Content/ContentExtractor.php ;;
  guided)    # commit 8d57270
    run --runs=1 --guided --label="elpx guided TASK-055 2026-12" --out=/tmp/oer-eval-guided.json ;;
  *) echo "usage: $0 truth|baseline|after-054|fair|guided [OUT_DIR]" >&2; exit 2 ;;
esac
# Copy the report out of the container the same day: its /tmp is not durable.
for f in $(docker exec "$C" sh -c 'ls -t /tmp/oer-eval-*.json | head -1'); do docker cp "$C:$f" "$OUT/"; done
