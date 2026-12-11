<?php

// Read-only analysis of TASK-068 reports: recall@K of the declared leaves in the ranking each run
// offered (reranker order first, then Jev's P(yes) order). Usage: php recall-at-k.php report.json...
$Ks = [3, 4, 6, 10];
printf("%-34s %-9s %s\n", 'report', 'dim', 'recall@3 / @4 / @6 / @10  [reranked steps]');
foreach (array_slice($argv, 1) as $file) {
    $r = json_decode((string) file_get_contents($file), true);
    foreach (['lrmi:teaches', 'lrmi:assesses'] as $dim) {
        $hits = array_fill_keys($Ks, 0);
        $tot = 0;
        $rr = 0;
        $steps = 0;
        foreach ($r['items'] as $it) {
            $truth = array_map('intval', $it['truth'][$dim] ?? []);
            if (!$truth) {
                continue;
            }
            foreach ($it['runs'] ?? [] as $run) {
                $st = $run['leaf_steps'][$dim] ?? null;
                if (!$st) {
                    continue;
                }
                $steps++;
                $p = $st['probabilities'] ?? [];
                arsort($p);
                $jev = array_map('intval', array_keys($p));
                if (!empty($st['reranked'])) {
                    $rr++;
                    $rank = array_values(array_unique(array_merge($st['reranked'], $jev)));
                } else {
                    $rank = $jev;
                }
                $tot += count($truth);
                foreach ($Ks as $K) {
                    $hits[$K] += count(array_intersect(array_slice($rank, 0, $K), $truth));
                }
            }
        }
        printf(
            "%-34s %-9s %s  [%d/%d]\n",
            basename($file, '.json'),
            substr($dim, 5),
            implode(' / ', array_map(fn ($K) => sprintf('%.2f', $hits[$K] / max(1, $tot)), $Ks)),
            $rr,
            $steps
        );
    }
}
