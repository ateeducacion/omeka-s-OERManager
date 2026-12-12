"""List OpenRouter prices (USD per million tokens). Usage: curl -s https://openrouter.ai/api/v1/models > m.json; python3 -I openrouter-prices.py m.json"""
import json,sys
d=json.load(open(sys.argv[1]))["data"]
for m in d:
    vendor=m["id"].split("/")[0]
    if vendor not in ("anthropic","google","openai","deepseek","qwen","mistralai"): continue
    p=m.get("pricing",{})
    try: i=float(p.get("prompt",0))*1e6; o=float(p.get("completion",0))*1e6
    except: continue
    if i<=0 or i>4: continue
    print(f"{m['id']:45} in ${i:5.2f}/M out ${o:6.2f}/M ctx {m.get('context_length')}")
