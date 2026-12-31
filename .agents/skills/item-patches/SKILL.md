---
name: item-patches
description: Write patches of templates and families for the Nadybot/Items repository, which adds missing items to Nadybot's item data export (nadybot.github.io/Items/rk{dim}-items.json). Use when an item, a QL or a QL range is missing from the bot's item database (aodb, item_groups) — e.g. a recipe item reported as "Item not in game", a "high ID … is … not …" warning, or two items of one QL range that should be one family — and when asked to export templates or families.
---

# Item patches

The bot's item tables come from the export at
`https://nadybot.github.io/Items/rk{dim}-items.json`
(format: `src/Modules/ITEMS_MODULE/docs/ItemDataFormat.md`). It is built by the
repository [Nadybot/Items](https://github.com/Nadybot/Items) (usually checked out at
`../Items`, read its `AGENTS.md`): what the client's export lacks is added from the patch
files there, by the merger in the same repository. A patch is the export format with only
`templates` and/or `families`.

**A patch never has a `version`.** The build makes the version from the git history of
the Items repository; a patch with a `version` (or any key other than
`templates` and `families`) aborts the whole merge.

## What goes in

- **Template**: an AOID the export does not have at all, read from the client extraction
  `aoitems.db` (in the repository root, not in git): name, QL and the stats the importer
  uses (0 flags, 30 can, 79 icon, 298 slot, 76 item class).
- **Family**: one item over a QL range, `[[lowId, lowQl], [highId, highQl]]`, e.g. the
  Portable Surgery Clinic from 43552 (QL 1) to 43551 (QL 200). Both AOIDs need a
  template, in the export or in the patch. Without a family the bot only knows the two
  ends as separate items, and a recipe item `{"lowId": 43552, "highId": 43551, …}` is
  "not in game".

Patches only add. The merger aborts, writing nothing, if a template is already in the
export or another patch, an AOID is already in a family, a QL is outside 1..500, the low
QL is above the high QL, or the patch adds nothing. Only add what is in the game — check
it (in game, or ask the maintainer) before writing a family that the export does not have.

## Writing a patch

Download the current export into the scratchpad and run `patch.py`; it does the checks
the merger does, so what it writes merges:

```sh
S=<scratchpad>; mkdir -p $S/items && curl -s --compressed -o $S/items/rk5-items.json \
	https://nadybot.github.io/Items/rk5-items.json
python3 -I .agents/skills/item-patches/patch.py --base $S/items/rk5-items.json \
	--aoitems aoitems.db --out $S/items/surgery-clinic.json \
	--family 43552:43551 --family 87810:87814
```

- `--template AOID` adds a template from `aoitems.db` (repeatable).
- `--family LOWID:HIGHID[:NAME]` adds a family (repeatable); without a name the importer
  derives one from the shared words of both template names ("Portable Surgery Clinic").
  Give a name when they share too little.
- `--chain AOID,AOID,...[:NAME]` adds one family over several templates in QL order,
  each part from its template's QL up to the next one's QL - 1, the last up to its own:
  the Mass Relocating Robots of QL 1, 35, 70, …, 205 become
  `[[155545, 1], [155546, 34]], [[155546, 35], [155588, 69]], …` (like the Photon Particle
  Emitter in the export).
- One patch per topic, named after it (`surgery-clinic.json`).

## Handing it over

Put the patch into `patches/` of the Items repository, or into `patches/rk<n>/` if it is only
for the server with the dimension number n, and check it there with
`VERSION=test bin/build.sh`. Without a checkout, give the maintainer the file's path. The
maintainer commits and pushes, which publishes the export. Until it is published and
imported (`!itemsupdate`), the bot does not know the items, so a recipe that needs them still warns; keep such a recipe change apart until then, or say so.
