#!/bin/sh
# TASK-068 classifier test: 13 REA (stratified, seed 1, <=40 MB, no earlier timeouts) x 2 runs, blind, read only.
# Jev and the gemini reranker as stored; only the classifier's own calls change.
C=omeka-s-moduletemplate-omekas-1
H=/var/www/html/volume/modules/OERManager/test/container/evaluation-set.php
D=$HOME/oer-evaluations
IDS=46062,46064,46070,46080,46090,46092,46108,46118,46122,46126,46150,46154,62201
total=0
for spec in "cls-gpt-5.6-luna:openai/gpt-5.6-luna" "cls-gpt-5.4-nano:openai/gpt-5.4-nano"; do
  name=${spec%%:*}; model=${spec#*:}
  docker exec $C php $H --runs=2 --ids=$IDS --classifier="$model" --classifier-reasoning=low \
    --label="TASK-068 classifier: $model (blind, 13x2)" --out=/tmp/oer-$name.json > $D/2026-12-11-$name.log 2>&1
  docker exec $C cat /tmp/oer-$name.json > $D/2026-12-11-$name.json
  cost=$(awk '/^== ALL/{p=1} p && /cost:/{sub(/.*total \$/, ""); sub(/,.*/, ""); print; exit}' $D/2026-12-11-$name.log)
  total=$(echo "$total + $cost" | bc)
  echo "$name done: \$$cost, total \$$total"
  if [ "$(echo "$total > 2" | bc)" = 1 ]; then echo "STOP: over \$2"; exit 0; fi
done
echo "ALL DONE total \$$total"
