"""Rebuild runs.csv from the raw reports. Usage: python3 -I summarize.py RAW_DIR [DATE] > runs.csv

DATE (default 2026-12-16) selects RAW_DIR/DATE-*.json. Copied from the 2026-12-10 record, plus the
classifier override columns; the 2026-12-16 copy adds the hint mode."""
import csv, glob, json, os, sys

DIMS = [('level', 'lrmi:educationalLevel'), ('subject', 'schema:about'),
        ('teaches', 'lrmi:teaches'), ('assesses', 'lrmi:assesses')]
rows = []
for f in sorted(glob.glob(os.path.join(sys.argv[1], (sys.argv[2] if len(sys.argv) > 2 else '2026-12-16') + '-*.json'))):
    d = json.load(open(f)); s = d.get('summary') or {}; c = d.get('config') or {}
    row = {'report': os.path.basename(f), 'label': c.get('label') or '(ground truth only, --no-llm)',
           'commit_recorded': c.get('commit', ''), 'mode': c.get('mode', ''),
           'model_override': c.get('model_override', ''), 'rerank_model': c.get('rerank_model', ''),
           'rerank_reasoning': c.get('rerank_reasoning', ''),
           'classifier_override': c.get('classifier_override', ''),
           'classifier_reasoning': c.get('classifier_reasoning', ''), 'hint': c.get('hint', ''), 'rea': len(d.get('items') or {}),
           'runs_total': s.get('runs', ''), 'failed_runs': s.get('failed_runs', '')}
    dims = s.get('dimensions') or {}
    for short, key in DIMS:
        m = (dims.get(key) or {}).get('micro') or {}
        for k in ('precision', 'recall', 'f1'):
            row[f'{short}_{k}'] = round(m[k], 4) if k in m else ''
        for k in ('tp', 'fp', 'fn'):
            row[f'{short}_{k}'] = m.get(k, '')
    row['declared_leaves_hit'] = s.get('declared_leaves_hit', '')
    row['course_exact'] = s.get('course_exact', '')
    lat = s.get('latency_s') or {}
    row['latency_mean_s'] = round(lat['mean'], 2) if lat.get('mean') is not None else ''
    row['latency_p90_s'] = round(lat['p90'], 2) if lat.get('p90') is not None else ''
    cost = s.get('cost') or {}
    row['cost_total_usd'] = round(cost['total'], 6) if cost.get('total') is not None else ''
    row['cost_per_run_usd'] = round(cost['per_run'], 6) if cost.get('per_run') is not None else ''
    row['tokens_in'] = cost.get('tokens_in', ''); row['tokens_out'] = cost.get('tokens_out', '')
    bm = cost.get('by_model') or {}
    if isinstance(bm, dict):
        row['models_resolved'] = ' '.join(f"{k}:{v['calls']}calls:${v['cost']:.4f}" for k, v in sorted(bm.items()))
    rows.append(row)
keys = list(dict.fromkeys(k for r in rows for k in r))
w = csv.DictWriter(sys.stdout, keys); w.writeheader(); w.writerows(rows)
