#!/bin/sh
# Decision 2026-12-16 measurement: 13 REA (the 2026-12-11 classifier subset) x 3 runs, read only.
# strict fallback (commit 6a96e03): truth and wrong hints; blind baseline reused from the first batch.
C=omeka-s-moduletemplate-omekas-1
H=/var/www/html/volume/modules/OERManager/test/container/evaluation-set.php
D=$HOME/oer-evaluations
IDS=46062,46064,46070,46080,46090,46092,46108,46118,46122,46126,46150,46154,62201
total=0
for spec in "hint-truth-strict:--hint=truth" "hint-wrong-strict:--hint=wrong"; do
  name=${spec%%:*}; flag=${spec#*:}
  docker exec $C php $H --runs=3 --ids=$IDS $flag \
    --label="Existing-anchor hint: $name (13x3)" --out=/tmp/oer-$name.json > $D/2026-12-16-$name.log 2>&1
  docker exec $C cat /tmp/oer-$name.json > $D/2026-12-16-$name.json
  cost=$(awk '/^== ALL/{p=1} p && /cost:/{sub(/.*total \$/, ""); sub(/,.*/, ""); print; exit}' $D/2026-12-16-$name.log)
  total=$(echo "$total + ${cost:-0}" | bc)
  echo "$name done: \$$cost, total \$$total"
  if [ "$(echo "$total > 2" | bc)" = 1 ]; then echo "STOP: over \$2"; exit 0; fi
done
echo "ALL DONE total \$$total"
