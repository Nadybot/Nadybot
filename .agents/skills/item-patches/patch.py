#!/usr/bin/env python3
"""Write a patch of templates and families for the Nadybot/Items repository.

A patch adds what the item data export (https://nadybot.github.io/Items/rk{dim}-items.json)
lacks: templates read from a client extraction (aoitems.db) and families joining
templates into one item. It never has a "version": the build of the repository
makes it from the git history.

    python3 -I patch.py --base rk5-items.json --aoitems aoitems.db --out patch.json \
        [--template AOID]... [--family LOWID:HIGHID[:NAME]]... [--chain AOID,AOID,...[:NAME]]...

The checks are those its merger aborts on, so a patch this script writes merges.
"""
import argparse
import json
import sqlite3
import sys

# Item class (stat 76) by the type column of tblAOItems
ITEM_CLASS = {"Weapon": 1, "Armor": 2, "Implant": 3, "Spirit": 5}


def fail(msg: str) -> None:
	print(f"error: {msg}", file=sys.stderr)
	sys.exit(1)


def family_spec(text: str) -> tuple[int, int, str | None]:
	parts = text.split(":", 2)
	if len(parts) < 2 or not parts[0].isdigit() or not parts[1].isdigit():
		raise argparse.ArgumentTypeError(f"{text!r} is not LOWID:HIGHID[:NAME]")
	return int(parts[0]), int(parts[1]), (parts[2] if len(parts) == 3 and parts[2] else None)


def chain_spec(text: str) -> tuple[list[int], str | None]:
	ids, _, name = text.partition(":")
	parts = ids.split(",")
	if len(parts) < 2 or not all(p.isdigit() for p in parts):
		raise argparse.ArgumentTypeError(f"{text!r} is not AOID,AOID,...[:NAME]")
	return [int(p) for p in parts], (name or None)


def template(db: sqlite3.Connection, aoid: int) -> dict:
	row = db.execute(
		"select name, ql, type, flags, properties, icon, islot from tblAOItems where aoid = ?",
		(aoid,),
	).fetchone()
	if row is None:
		fail(f"{aoid} is not in the client extraction")
	name, ql, kind, flags, props, icon, slot = row
	stats = {"0": flags, "30": props, "79": icon}
	if slot:
		stats["298"] = slot
	if kind in ITEM_CLASS:
		stats["76"] = ITEM_CLASS[kind]
	if not name:
		fail(f"{aoid} has no name")
	if not 1 <= ql <= 500:
		fail(f"{aoid} has QL {ql}, not 1..500")
	return {"name": name, "ql": ql, "stats": stats}


def main() -> None:
	args = argparse.ArgumentParser(description=__doc__.splitlines()[0])
	args.add_argument("--base", required=True, help="the export to patch")
	args.add_argument("--aoitems", required=True, help="the client extraction (aoitems.db)")
	args.add_argument("--out", required=True, help="the patch to write")
	args.add_argument("--template", type=int, action="append", default=[], help="an AOID to add")
	args.add_argument("--family", type=family_spec, action="append", default=[], help="LOWID:HIGHID[:NAME]")
	args.add_argument(
		"--chain", type=chain_spec, action="append", default=[],
		help="AOID,AOID,...[:NAME]: one item over the QLs of these templates, each part up to the next one's QL - 1",
	)
	opts = args.parse_args()

	base = json.load(open(opts.base, encoding="utf-8"))
	have = base["templates"]
	in_family = {step[0] for fam in base.get("families", []) for item in fam["items"] for step in item}
	db = sqlite3.connect(f"file:{opts.aoitems}?mode=ro", uri=True)

	patch: dict = {"templates": {}, "families": []}
	for aoid in opts.template:
		if str(aoid) in have:
			fail(f"{aoid} ({have[str(aoid)]['name']}) is already in the base")
		if str(aoid) in patch["templates"]:
			fail(f"{aoid} is given twice")
		patch["templates"][str(aoid)] = template(db, aoid)

	used: set[int] = set()
	for low, high, name in opts.family:
		steps = []
		for aoid in dict.fromkeys((low, high)):
			tpl = patch["templates"].get(str(aoid)) or have.get(str(aoid))
			if tpl is None:
				fail(f"{aoid} has no template; add it with --template {aoid}")
			if aoid in in_family:
				fail(f"{aoid} ({tpl['name']}) is already in a family of the base")
			if aoid in used:
				fail(f"{aoid} is in two families")
			if "ql" not in tpl:
				fail(f"{aoid} ({tpl['name']}) has no QL")
			used.add(aoid)
			steps.append([aoid, tpl["ql"]])
		if len(steps) == 2 and steps[0][1] > steps[1][1]:
			fail(f"{low}:{high}: QL {steps[0][1]} is above QL {steps[1][1]}")
		family = {"items": [steps]}
		if name is not None:
			family = {"name": name, **family}
		patch["families"].append(family)

	for aoids, name in opts.chain:
		tpls = []
		for aoid in aoids:
			tpl = patch["templates"].get(str(aoid)) or have.get(str(aoid))
			if tpl is None:
				fail(f"{aoid} has no template; add it with --template {aoid}")
			if aoid in in_family:
				fail(f"{aoid} ({tpl['name']}) is already in a family of the base")
			if aoid in used:
				fail(f"{aoid} is in two families")
			if "ql" not in tpl:
				fail(f"{aoid} ({tpl['name']}) has no QL")
			tpls.append(tpl)
		used.update(aoids)
		items = []
		for i in range(len(aoids) - 1):
			low, high = tpls[i]["ql"], tpls[i + 1]["ql"]
			last = i == len(aoids) - 2
			if low >= high:
				fail(f"{aoids[i + 1]} has QL {high}, not above {low}")
			items.append([[aoids[i], low], [aoids[i + 1], high if last else high - 1]])
		family = {"items": items}
		if name is not None:
			family = {"name": name, **family}
		patch["families"].append(family)

	for aoid, tpl in patch["templates"].items():
		if int(aoid) not in used and "ql" not in tpl:
			fail(f"{aoid} has no QL and is in no family")
	patch = {k: v for k, v in patch.items() if v}
	if not patch:
		fail("the patch adds nothing")
	assert "version" not in patch
	with open(opts.out, "w", encoding="utf-8") as f:
		json.dump(patch, f, indent="\t", ensure_ascii=False)
		f.write("\n")
	print(f"{len(patch.get('templates', {}))} templates, {len(patch.get('families', []))} families -> {opts.out}")


if __name__ == "__main__":
	main()
