#!/usr/bin/env python3
"""Export items from an AOIA (Plus) item database into Nadybot's item data format.

Give it item IDs (AOIDs) and it prints a document that a Nadybot can import with
`!itemsupdate`, see src/Modules/ITEMS_MODULE/docs/ItemDataFormat.md. Items that are
not in the AOIA database are listed on stderr and left out. The document is a
complete export on its own: importing it replaces the whole item database, it never
adds up to the data that is there. AOIA stores one row per (AOID, QL), so every
item becomes a template with its QL and no family, an item with only one QL.

Usage:
	export-aoia-items.py ID ... [-o items.json]
	export-aoia-items.py --db /path/to/aoitems.db 145848,148848 242677

Flags:
	-o, --out   write the JSON to this file instead of stdout
	--db        the AOIA SQLite database
	            (default: $AOIA_DB or the AOIA Plus path of a standard Wine prefix)
	--version-label   what to put into "version" (default: "aoia-partial")
"""
import argparse
import json
import os
import sqlite3
import sys

# tblAOItems column → item data stat ID, see docs/ItemDataFormat.md
STAT_MAP = [
	("flags", "0"),        # ItemStat::Flags
	("properties", "30"),  # ItemStat::Can
	("icon", "79"),        # ItemStat::Icon
	("islot", "298"),      # ItemStat::Slot
]

DEFAULT_DB = os.environ.get("AOIA_DB") or os.path.join(
	os.environ["HOME"], "Games/aoia/drive_c/users/mark/Local Settings/"
	"Application Data/Hallucina Software/AOIAPlus/aoitems.db")


def parse_ids(args: list) -> list:
	"""The AOIDs on the command line, plain numbers or comma separated, as (aoid, as written)"""
	ids = []
	for arg in args:
		for part in arg.split(","):
			part = part.strip()
			if part:
				ids.append((int(part, 10), part))
	return ids


def fetch(cur, aoids: list) -> list:
	q = ",".join(str(aoid) for aoid in aoids)
	return cur.execute(
		"SELECT aoid, name, ql, icon, islot, flags, properties, type "
		f"FROM tblAOItems WHERE aoid IN ({q}) ORDER BY aoid").fetchall()


def build_document(rows, version_label: str) -> (dict, list):
	"""The item data document of the rows, with the notes about skipped rows"""
	document = {"version": version_label, "templates": {}}
	notes = []
	for aoid, name, ql, icon, islot, flags, properties, typ in rows:
		if ql is None:
			notes.append(
				f"skipping {aoid} \"{name}\": no QL in the AOIA database, "
				"the importer cannot turn it into an item")
			continue
		template = {"name": name, "ql": ql}
		stats = {
			stat: value for (column, stat), value in zip(STAT_MAP, [flags, properties, icon, islot])
			if value is not None
		}
		if stats:
			template["stats"] = stats
		if typ:
			template["types"] = [typ]
		document["templates"][str(aoid)] = template
	return document, notes


def main() -> int:
	parser = argparse.ArgumentParser(
		description="Export AOIA items into Nadybot's item data format.", allow_abbrev=False)
	parser.add_argument("ids", nargs="+", metavar="ID",
		help="one or more AOIDs, plain numbers or comma separated")
	parser.add_argument("-o", "--out", metavar="FILE",
		help="write the JSON to this file instead of stdout")
	parser.add_argument("--db", default=DEFAULT_DB, metavar="FILE",
		help="the AOIA SQLite database")
	parser.add_argument("--version-label", default="aoia-partial", metavar="TEXT",
		help='what to put into "version" (default: "aoia-partial")')
	args = parser.parse_args()

	ids = parse_ids(args.ids)
	if not ids:
		parser.print_usage(sys.stderr)
		return 2

	db = sqlite3.connect(args.db)
	try:
		rows = list(fetch(db.cursor(), [aoid for aoid, _ in ids]))
	except sqlite3.Error as e:
		print(f"cannot read {args.db}: {e}", file=sys.stderr)
		return 1
	finally:
		db.close()

	found = {row[0] for row in rows}
	for text in [text for aoid, text in ids if aoid not in found]:
		print(f"not in the AOIA database: {text}", file=sys.stderr)

	document, notes = build_document(rows, args.version_label)
	for note in notes:
		print(note, file=sys.stderr)
	if not document["templates"]:
		print("none of the IDs became a template, no document written", file=sys.stderr)
		return 1

	text = json.dumps(document, ensure_ascii=False, indent="\t") + "\n"
	if args.out:
		with open(args.out, "w", encoding="utf-8") as fh:
			fh.write(text)
		count = len(document["templates"])
		print(f"{count} template{'s'[:count != 1]} written to {args.out}", file=sys.stderr)
	else:
		print(text, end="")
	return 0


if __name__ == "__main__":
	sys.exit(main())
