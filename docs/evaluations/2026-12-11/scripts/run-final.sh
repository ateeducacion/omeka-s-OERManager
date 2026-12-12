#!/bin/sh
# TASK-068 confirmation: full set (54 REA) x 3 runs, blind, read only, current stored settings, code 79609aa.
S=${TMPDIR:-/tmp}
C=omeka-s-moduletemplate-omekas-1
H=/var/www/html/volume/modules/OERManager/test/container/evaluation-set.php
D=$HOME/oer-evaluations
total=0
for spec in "final-jev:" "final-rr-gemini-3.7-flash:google/gemini-3.7-flash" "final-rr-gpt-5.6-luna:openai/gpt-5.6-luna"; do
  name=${spec%%:*}; model=${spec#*:}
  if [ -n "$model" ]; then set -- --rerank="$model" --rerank-reasoning=low; else set --; fi
  docker exec $C php $H --runs=3 "$@" --label="TASK-068 final: $name (blind, 54x3)" --out=/tmp/oer-$name.json > $S/$name.log 2>&1
  docker cp -q $C:/tmp/oer-$name.json $D/2026-12-11-$name.json; cp $S/$name.log $D/2026-12-11-$name.log
  cost=$(grep -m1 "cost: total" $S/$name.log | sed -E 's/.*total \$([0-9.]+).*/\1/')
  total=$(echo "$total + ${cost:-0}" | bc)
  echo "$name done: \$${cost:-?}, total \$$total"
  if [ "$(echo "$total > 6" | bc)" = 1 ]; then echo "STOP: budget"; break; fi
done
echo "ALL DONE total \$$total"
