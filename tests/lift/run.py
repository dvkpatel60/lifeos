"""Runs the scenarios and prints what each feature saves. Start it with tests/run-lift-check.sh."""

import json
import os
import sys
import time

from harness import App
from scenarios import SCENARIOS


def describe(row):
    if row["kind"] == "warning":
        return "WARNING  " + row["what"]
    if row["kind"] == "cost":
        return f"{'cost':<9}{row['what']}: {row['helped']}"
    return f"{row['kind']:<9}{row['what']}: {row['hand']} -> {row['helped']}"


def main():
    wanted = sys.argv[1:] or list(SCENARIOS)
    unknown = [name for name in wanted if name not in SCENARIOS]
    if unknown:
        sys.exit(f"Unknown: {', '.join(unknown)}. Choose from: {', '.join(SCENARIOS)}")
    shots = os.environ["LIFT_OUT"]
    app = App(os.environ["LIFT_URL"], os.environ["LIFEOS_USERNAME"], os.environ["LIFEOS_PASSWORD"], shots)
    results = []
    try:
        for name in wanted:
            began, error, saved = time.time(), None, []
            try:
                saved = SCENARIOS[name](app)
                errors = app.page_errors()
                if errors:
                    raise AssertionError(f"page errors: {errors[:3]}")
            except Exception as problem:  # One broken feature must not hide the others.
                error = (str(problem).split("\n")[0] or type(problem).__name__)[:400]
                app.shot("failed-" + name.replace(" ", "-").lower())
                app.page_errors()
            results.append({"feature": name, "passed": error is None, "error": error, "saved": saved, "seconds": round(time.time() - began, 1)})
            print(f"{'PASS' if error is None else 'FAIL'}  {name:<17}{results[-1]['seconds']:>5}s  {error or ''}", flush=True)
            for row in saved:
                print("      " + describe(row), flush=True)
    finally:
        app.driver.quit()
    with open(os.path.join(shots, "results.json"), "w", encoding="utf-8") as file:
        json.dump(results, file, indent=1)
    failed = sum(not result["passed"] for result in results)
    print(f"\n{len(results) - failed} of {len(results)} passed. Screenshots: {shots}")
    sys.exit(bool(failed))


if __name__ == "__main__":
    main()
