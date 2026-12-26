"""Agent Hub starter script.

Run: python3 script.py
Reads workflow.json and prints each step in order.
Replace run_step() with your own agent calls.
"""
import json
from pathlib import Path

def run_step(step, context):
    print(f"[{step['name']}] role={step['agent_role']} input={step['input']}")
    context[step["id"]] = f"{step['output']} ready"
    return context

def main():
    workflow = json.loads(Path(__file__).with_name("workflow.json").read_text())
    print(workflow["name"], "v" + workflow["version"])
    context = {}
    for step in workflow["steps"]:
        context = run_step(step, context)
    print("Done:", context)

if __name__ == "__main__":
    main()
