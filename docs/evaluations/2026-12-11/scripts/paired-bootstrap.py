"""Paired bootstrap over REA of micro F1 differences (TASK-068).

Usage: python3 -I paired-bootstrap.py BASE.json ALT.json [ALT2.json ...]

Each REA is a unit: its TP/FP/FN are summed over its runs, and REA are resampled
with replacement (10 000 draws, seed 1) to give the 95 % interval of
F1(alt) - F1(base) on the REA both reports share. Also prints the share of draws
where the alternative is better, and in how many REA it wins or loses.
"""
import json
import os
import random
import sys

DIMS = ['lrmi:teaches', 'lrmi:assesses', 'lrmi:educationalLevel', 'schema:about']
DRAWS = 10000


def per_rea(path):
    data = json.load(open(path))
    out = {}
    for rea, item in data['items'].items():
        runs = [r for r in item.get('runs', []) if r.get('scores')]
        if not runs:
            continue
        out[rea] = {d: tuple(sum(r['scores'][d].get(k, 0) for r in runs) for k in ('tp', 'fp', 'fn')) for d in DIMS}
    cost = (data['summary'].get('cost') or {}).get('per_run')
    return out, cost


def f1(rows, dim):
    tp = sum(r[dim][0] for r in rows)
    fp = sum(r[dim][1] for r in rows)
    fn = sum(r[dim][2] for r in rows)
    return 2 * tp / max(1, 2 * tp + fp + fn)


def money(cost):
    return 'n/a' if cost is None else f'${cost:.4f}'


def main():
    base, base_cost = per_rea(sys.argv[1])
    print(f'base {os.path.basename(sys.argv[1])}: {len(base)} REA, cost per proposal {money(base_cost)}')
    for path in sys.argv[2:]:
        alt, cost = per_rea(path)
        keys = sorted(set(base) & set(alt))
        print(f'\n{os.path.basename(path)}: {len(keys)} paired REA, cost per proposal {money(cost)}')
        if not keys:
            continue
        rng = random.Random(1)
        draws = [[rng.choice(keys) for _ in keys] for _ in range(DRAWS)]
        for dim in DIMS:
            observed = f1([alt[k] for k in keys], dim) - f1([base[k] for k in keys], dim)
            diffs = sorted(f1([alt[k] for k in s], dim) - f1([base[k] for k in s], dim) for s in draws)
            low, high = diffs[int(0.025 * DRAWS)], diffs[int(0.975 * DRAWS) - 1]
            better = sum(1 for d in diffs if d > 0) / DRAWS
            wins = sum(1 for k in keys if f1([alt[k]], dim) > f1([base[k]], dim))
            losses = sum(1 for k in keys if f1([alt[k]], dim) < f1([base[k]], dim))
            print(f'  {dim:22} base {f1([base[k] for k in keys], dim):.3f} alt {f1([alt[k] for k in keys], dim):.3f}'
                  f'  dF1 {observed:+.3f}  95% [{low:+.3f}, {high:+.3f}]  P(better) {better:.2f}'
                  f'  REA won/lost {wins}/{losses}')


main()
