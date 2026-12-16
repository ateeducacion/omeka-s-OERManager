"""Existing-anchor hint: blind vs truth vs wrong (2026-12-16).

Usage: python3 -I compare.py BLIND.json ALT.json [ALT2.json ...]

Per report: micro precision/recall/F1 per dimension (TP/FP/FN summed over all runs),
mean cost, wall time and curricular-phase time per proposal. Then, per alternative,
a paired bootstrap over REA (10 000 draws, seed 1) of the F1, precision and recall
differences against BLIND, as in docs/evaluations/2026-12-11/scripts/paired-bootstrap.py.
"""
import json
import os
import random
import statistics
import sys

DIMS = ['lrmi:teaches', 'lrmi:assesses', 'lrmi:educationalLevel', 'schema:about']
DRAWS = 10000


def load(path):
    data = json.load(open(path))
    per_rea, runs = {}, []
    for rea, item in data['items'].items():
        ok = [r for r in item.get('runs', []) if r.get('scores')]
        if not ok:
            continue
        runs.extend(ok)
        per_rea[rea] = {d: tuple(sum(r['scores'][d].get(k, 0) for r in ok) for k in ('tp', 'fp', 'fn')) for d in DIMS}
    return data, per_rea, runs


def prf(rows, dim):
    tp = sum(r[dim][0] for r in rows)
    fp = sum(r[dim][1] for r in rows)
    fn = sum(r[dim][2] for r in rows)
    return tp / max(1, tp + fp), tp / max(1, tp + fn), 2 * tp / max(1, 2 * tp + fp + fn)


def describe(path):
    data, per_rea, runs = load(path)
    s = data['summary']
    cost = [r['usage'].get('cost') or 0 for r in runs]
    wall = [r.get('elapsed') or 0 for r in runs]
    cur = [(r.get('timings') or {}).get('curricular_ms', 0) / 1000 for r in runs]
    calls = [r['usage'].get('calls', 0) for r in runs]
    print(f'{os.path.basename(path)}: {len(per_rea)} REA, {len(runs)} runs, failed {s.get("failed_runs")}, '
          f'total ${s["cost"]["total"]:.4f}')
    print(f'  per proposal: cost ${statistics.mean(cost):.4f}, LLM calls {statistics.mean(calls):.1f}, '
          f'wall {statistics.mean(wall):.1f}s (median {statistics.median(wall):.1f}s), '
          f'curricular {statistics.mean(cur):.1f}s')
    rows = list(per_rea.values())
    for dim in DIMS:
        p, r, f = prf(rows, dim)
        print(f'  {dim:22} P {p:.3f}  R {r:.3f}  F1 {f:.3f}')
    steps = [r['hint_step'] for r in runs if r.get('hint_step')]
    if steps:
        print(f'  hint: confirmed {sum(1 for h in steps if h.get("confirmed") is True)}, '
              f'rejected {sum(1 for h in steps if h.get("confirmed") is False)}, '
              f'unchecked {sum(1 for h in steps if h.get("confirmed") is None)}, '
              f'fell back {sum(1 for h in steps if h.get("fallback"))} of {len(steps)}')
    for key in ('course_exact', 'course_in_cycle', 'declared_leaves_hit', 'cycle_leaves_hit'):
        if key in s:
            print(f'  {key}: {json.dumps(s[key])}')
    return per_rea


def bootstrap(base, alt, label):
    keys = sorted(set(base) & set(alt))
    print(f'\n{label}: {len(keys)} paired REA')
    rng = random.Random(1)
    draws = [[rng.choice(keys) for _ in keys] for _ in range(DRAWS)]
    for dim in DIMS:
        for idx, name in ((2, 'F1'), (0, 'P'), (1, 'R')):
            def m(src, ks):
                return prf([src[k] for k in ks], dim)[idx]
            observed = m(alt, keys) - m(base, keys)
            diffs = sorted(m(alt, s) - m(base, s) for s in draws)
            low, high = diffs[int(0.025 * DRAWS)], diffs[int(0.975 * DRAWS) - 1]
            better = sum(1 for d in diffs if d > 0) / DRAWS
            extra = ''
            if name == 'F1':
                wins = sum(1 for k in keys if m(alt, [k]) > m(base, [k]))
                losses = sum(1 for k in keys if m(alt, [k]) < m(base, [k]))
                extra = f'  REA won/lost {wins}/{losses}'
            head = dim if name == 'F1' else ''
            print(f'  {head:22} d{name:2} {observed:+.3f}  95% [{low:+.3f}, {high:+.3f}]  P(better) {better:.2f}{extra}')


def main():
    reports = [(p, describe(p)) for p in sys.argv[1:]]
    print()
    base_path, base = reports[0]
    for path, alt in reports[1:]:
        bootstrap(base, alt, f'{os.path.basename(path)} vs {os.path.basename(base_path)}')


main()
