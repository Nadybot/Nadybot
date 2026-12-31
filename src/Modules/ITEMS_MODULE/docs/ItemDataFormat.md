# Item data format

The item tables — `aodb`, plus `item_groups`, `item_group_names`, `item_buffs`,
`item_types` and `weapon_attributes` — are filled by importing one JSON document per
dimension. `ItemDataController` downloads it from the `item_data_url` setting (default
[https://nadybot.github.io/Items/rk{dimension}-items.json](https://nadybot.github.io/Items/)), checks
the URL when the bot is ready, every 24 hours and on `!itemsupdate`, and replaces the
tables with it in a single transaction. The importer (`Import\ItemImporter`) reads the
document element by element through `Import\JsonElementSplitter`, so the size of the
document does not matter, only the size of its largest element (16 MB). Nano programs are
not part of the document: their buffs and types are added from the CSV files of the
module (`nano_buffs.csv`, `nano_types.csv`).

- Every section can stand anywhere in the document; there is no required order.
- `templates` is required — a document without it is rejected.
- Unknown sections at the top level are ignored; unknown fields inside an element are ignored, too.

## Overview

```json
{
	"version": "18.08.58.03",
	"families": [
		{"items": [[[144788, 1], [144788, 25]]]},
		{"name": "Photon Particle Emitter", "items": [[[149863, 25], [149862, 50]]]}
	],
	"templates": {
		"148848": {
			"name": "Programmed Photon Particle Emitter (A Maker's Touch)",
			"ql": 179,
			"stats": {"79": 83706},
			"types": ["Disc"],
			"froob_friendly": true
		}
	}
}
```

## version

A JSON string — a plain integer is accepted and turned into one — that is not empty. It
names the data in `aodb` and is stored as the `item_data_version` setting. A document
without a `version` element is rejected.

The version is also expected in a sidecar file: the URL of the document plus `.version`
(e.g. `rk5-items.json.version`), a plain text file with just the version. To skip a new
download, the bot compares the sidecar's version with the installed one; it therefore
does not have to download the document for that. If the sidecar cannot be fetched, only
`!itemsupdate force` goes on.

## families

`families` is a list of family objects. A family is one item in `aodb`: a chain of the
same item at its lowest and its highest QL, with one name for both. It groups every
AOID that belongs to the item, so an `!item` search finds all of them, and the family
name is what the search shows.

| Field | | |
|---|---|---|
| `items` | required | The item's steps at its QLs, at least one |
| `name` | optional | The name of the family in the search; derived from the template names if missing |

Each entry of `items` is a list of one or two steps, and a step is a pair `[aoid, ql]`:

```json
[[144788, 1], [144788, 25]]
```

- With one step, the item has only this one pair as its low and its high.
- With two steps, the first pair is the low (`lowid`, `lowql`) and the second the high
  (`highid`, `highql`) — the low QL must not be above the high QL.
- The QL is between 1 and 500.

The row of `aodb` is built from the templates of the low and the high pair: `name` from
the low template, `high_name` from the high one, icon, flags, slot and properties from
the low one, `froob_friendly` only if both templates are. The item is put in an item
group (all AOIDs of the family), and the group gets the family's name, or the name
derived from the shared words of both template names if the family has none.

A family without `items`, with no valid item left or whose item is filtered (see
"Templates") is skipped and counted, not an error.

## templates

`templates` is an object whose keys are the AOIDs as decimal strings and whose values
say what the template is:

```json
"148848": {
	"name": "Programmed Photon Particle Emitter (A Maker's Touch)",
	"ql": 179,
	"stats": {"79": 83706},
	"buffs": {…},
	"types": ["Disc"],
	"froob_friendly": true
}
```

| Field | | |
|---|---|---|
| `name` | required | The name of the template in the game |
| `ql` | optional | The reference QL of the template |
| `stats` | optional | An object: stat ID → value |
| `buffs` | optional | An object: attribute ID → amount |
| `types` | optional | A list of non-empty strings |
| `froob_friendly` | optional | Default `true` |

- `ql` is only stored (`low_ref_ql`, `high_ref_ql`). It is required for a template that
  no family references: a template without `ql` cannot become an item on its own.
- A template's key that is not a decimal string is skipped, as is a template without a name.

### stats

The stats are integer values by stat ID; these are the ones the importer uses:

| ID | Meaning | Used for |
|---|---|---|
| 0 | Flags | the `flags` column |
| 30 | Can | the `properties` column |
| 76 | Item class | the `type` column |
| 79 | Icon | the `icon` column |
| 298 | Slot | the `slot` column |
| 294 + 210 | Attack delay, recharge delay | If both are there, the item becomes a weapon in `weapon_attributes` |
| 374, 375 | Burst recharge, full auto recharge | Their weapon columns, empty if missing |
| 101, 134 | Multi melee, multi ranged | Their weapon columns, empty if missing |

An item becomes a weapon only with both of them; with none of them, the whole weapon
data is ignored. Whether a weapon allows
fling shot, fast attack, aimed shot, brawl or sneak attack is read from the `Can` stat
(properties), not from separate fields. The `type` column itself is derived from the item
class and the name of the low template; the export does not provide it.

### buffs and types

`buffs` is the ID of the attribute as the key, the amount as the value:

```json
"buffs": {"20": 18}
```

The value may instead be a list whose first element is the amount; anything else is
skipped. `types` is a list of strings that name the item type, e.g. `["Disc"]`. Both
land in `item_buffs` and `item_types`. Buffs and types of nano programs must not be in
the document: the bot adds those of the module's CSV files, and they would end up twice.

### The filter

Templates whose name matches this are not turned into items at all:

```text
/^.+ Implant.+(Shiny|Bright|Faded)|^(Blister Pack|Pill with)|_\d{3}$/
```

The `aodb` keeps one entry per planted implant with a full name, not one row per stat
combination. A family that references nothing but filtered templates is skipped.

## Items come from

| Source | Items |
|---|---|
| `families` | One item per entry of `items`, with a group and a family name |
| `templates` | Every AOID that no family references, as one item with the template's `ql` as its only QL |

Everything runs in a single transaction: the tables are cleared, the data is written,
and if the document fails anywhere, the old data is kept. Because the tables are
cleared, importing a small document replaces the whole item database — an export has to
be complete, not a patch on top of the old data.

## Not in the game

The list of templates that are not in the game comes from a second URL,
`item_not_in_game_url` (default
[https://nadybot.github.io/Items/rk{dimension}-not-in-game.json](https://nadybot.github.io/Items/)).
It is a JSON list of AOIDs with nothing else in it; an item whose low or high ID is on
the list gets `in_game = 0` and the bot tells you it is not obtainable. The setting
`none` turns the list off.

It, too, is verified against a `SHA256SUMS` file next to it if one is served.

## Where the data comes from

The default exports of RK4, RK5 and RK6 are built and published by the repository
[Nadybot/Items](https://github.com/Nadybot/Items): a base from the game client plus patches
with what it lacks. Missing items are added there. Lost Eden provides its own export.

## Serving an export

The URLs are plain HTTP(S) GETs of a body with up to 256 MB. The bot asks the server for
gzip or deflate; any other content encoding is an error, so answering with an
uncompressed body is fine. A `SHA256SUMS` file next to the document — the checksum of
the uncompressed file per line — is used to verify the download when served:
without it, the import only logs a warning.

So a directory with three files and any simple web server is all it takes:

```text
/items.json          the export
/items.json.version  the version line
/SHA256SUMS          optional checksums
```

`!config item_data_url` points the bot to it, and
`!itemsupdate` imports when the version differs. `!itemsupdate force` re-imports even
when the version is the same, or when there is no sidecar. The commands are for admins.
