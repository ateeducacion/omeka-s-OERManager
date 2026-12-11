#!/bin/sh
# TASK-068 runs of 2026-12-10: 10 REA x 2 runs, blind, read only. Paid (see ../README.md for costs).
# Code: commit cff154f (the first commit with --model, --rerank and --rerank-reasoning).
# Usage: run-task068.sh pass1|pass2|pass2-reasoning|pass3 [OUT_DIR] ; stops when the pass passes BUDGET USD.
set -eu
C=${CONTAINER:-omeka-s-moduletemplate-omekas-1}
H=/var/www/html/volume/modules/OERManager/test/container/evaluation-set.php
IDS=41433,46076,46094,41435,46100,46110,46128,46150,41440,46134
OUT=${2:-.}
case "${1:-}" in
  pass1)           FLAG=--model;  LABEL="TASK-068 pass 1"; BUDGET=${BUDGET:-4.5}; EXTRA=""
                   SPECS="current: gpt-4o-mini:openai/gpt-4o-mini haiku-5.5:anthropic/claude-haiku-5.5 gpt-5.6-luna:openai/gpt-5.6-luna gemini-3.7-flash:google/gemini-3.7-flash" ;;
  pass2)           FLAG=--rerank; LABEL="TASK-068 pass 2"; BUDGET=${BUDGET:-4.5}; EXTRA=""
                   SPECS="rr-gpt-4o-mini:openai/gpt-4o-mini rr-haiku-5.5:anthropic/claude-haiku-5.5 rr-gpt-5.6-luna:openai/gpt-5.6-luna" ;;
  pass2-reasoning) FLAG=--rerank; LABEL="TASK-068 pass 2"; BUDGET=${BUDGET:-3.0}; EXTRA="--rerank-reasoning=low"
                   SPECS="rr-sonnet-5.5:anthropic/claude-sonnet-5.5 rr-gemini-3.7-flash:google/gemini-3.7-flash" ;;
  pass3)           FLAG=--rerank; LABEL="TASK-068 pass 3 (reasoning low)"; BUDGET=${BUDGET:-1.5}; EXTRA="--rerank-reasoning=low"
                   SPECS="rrr-haiku-5.5:anthropic/claude-haiku-5.5 rrr-gpt-5.6-luna:openai/gpt-5.6-luna" ;;
  *) echo "usage: $0 pass1|pass2|pass2-reasoning|pass3 [OUT_DIR]" >&2; exit 2 ;;
esac
total=0
for spec in $SPECS; do
  name=${spec%%:*}; model=${spec#*:}
  if [ -n "$model" ]; then opt="$FLAG=$model $EXTRA"; else opt=""; fi
  # shellcheck disable=SC2086
  docker exec "$C" php "$H" --runs=2 --ids=$IDS $opt --label="$LABEL: $name (blind)" \
    --out=/tmp/oer-cmp-$name.json > "$OUT/cmp-$name.log" 2>&1 || true
  docker cp "$C:/tmp/oer-cmp-$name.json" "$OUT/" || true
  cost=$(grep -m1 "cost: total" "$OUT/cmp-$name.log" | sed -E 's/.*total \$([0-9.]+).*/\1/')
  total=$(echo "$total + ${cost:-0}" | bc)
  echo "$name done: \$${cost:-?}, total \$$total"
  if [ "$(echo "$total > $BUDGET" | bc)" = 1 ]; then echo "STOP: budget"; break; fi
done
