# Recipe format

A recipe says what happens in each step of a tradeskill process, and nothing about how it
looks: the bot renders it for each output (game, Discord, web UI) when it shows it. Recipes
are JSON files, one per recipe. Where to get an item is kept apart from the recipes, in the
item sources file (see the end of this document), so every recipe that uses an item shares it.

- Schema for editors: [`recipe.schema.json`](../recipe.schema.json); add
  `"$schema": "<relative path>/recipe.schema.json"` to a file to get completion and checks.
- The parser is `Format\RecipeParser`; it checks more than the schema can (see
  "Checks"), and its messages name the place of the error, e.g.
  `steps[1].ways[0].source: consumed is missing`.
- `Format\RecipeItemChecker` checks the items against the item database.
- Unknown fields are errors everywhere, so a typo (`"consumd"`) cannot go unnoticed.

## Overview

```json
{
	"name": "Perfected Diamondine Kick Pistol",
	"author": "Illork",
	"items": {
		"pistol":      {"lowId": 165168, "highId": 165168, "ql": 200},
		"iapu":        {"lowId": 257959, "highId": 257959, "ql": 250},
		"screwdriver": {"lowId": 150922, "highId": 150922, "ql": 10},
		"lowrecoil":   {"lowId": 257109, "highId": 257109, "ql": 300},
		"perfected":   {"lowId": 301901, "highId": 301901, "ql": 300}
	},
	"steps": [
		{
			"result": {"item": "lowrecoil"},
			"ways": [{
				"source": {"item": "iapu", "consumed": true},
				"target": {"item": "pistol", "consumed": true}
			}]
		},
		{
			"result": {"item": "perfected"},
			"ways": [{
				"source": {"item": "screwdriver", "consumed": false},
				"target": {"item": "lowrecoil", "consumed": true},
				"skills": [
					{"skillId": 158, "value": 2250},
					{"skillId": 125, "value": 2175},
					{"skillId": 126, "value": 2100}
				]
			}]
		}
	]
}
```

There is no list of ingredients: what one needs is derived from the steps (see "What is
needed").

## Recipe

| Field | | |
|---|---|---|
| `name` | required | The name of the recipe, usually the final product |
| `items` | required | All items of the recipe by alias, see "Items" |
| `steps` | required | The steps in order, at least one, see "Steps" |
| `author` | optional | Who wrote the recipe; left out if unknown |
| `notes` | optional | AoXML, see "Notes" |
| `partOf` | optional | The ID of the meta recipe this recipe belongs to, see "Meta recipes" |
| `$schema` | optional | For editors, ignored by the bot |

## Meta recipes

A process that ends in one of several products is one recipe per product. A meta recipe
groups them: it has a name, but no items and no steps, and every recipe that belongs to it
names it in `partOf`. A meta recipe can itself be part of another one, e.g. "Crepuscule
Armor" groups "Infantry Crepuscule Armor", which groups the six Infantry pieces.

```json
{"name": "Crepuscule Armor", "notes": "Very nice armor if you can get your hands on the ingredients."}
```

```json
{"name": "Infantry Crepuscule Armor", "partOf": 36}
```

| Field | | |
|---|---|---|
| `name` | required | The name of the group |
| `author` | optional | Who wrote the recipes |
| `notes` | optional | AoXML; what all parts share belongs here, not into every part |
| `partOf` | optional | The ID of the meta recipe this one belongs to |
| `$schema` | optional | For editors |

A file without `items` and `steps` is a meta recipe. The meta recipe does not list its parts:
they are found through their `partOf` and are shown sorted by name.

## Items

`items` maps an alias to an item. Steps only name aliases, so a recipe stays readable and
every item is defined once. An alias consists of letters, digits, `_` and `-`.

An item is its low ID, its high ID and a QL, or a QL range instead of the QL:

```json
"iapu":     {"lowId": 257959, "highId": 257959, "ql": 250},
"fragment": {"lowId": 136624, "highId": 136625, "minQl": 1, "maxQl": 200}
```

| Field | | |
|---|---|---|
| `lowId`, `highId` | required | The item's IDs; the same number twice if the item has only one |
| `ql` | either this | The one QL that is meant |
| `minQl`, `maxQl` | or both of these | The range of QLs that work |

There is no default: an item without `ql` and without `minQl`/`maxQl` is an error.
Every item has to be used by at least one step.

## Steps

A step combines a source with a target and gives a result. Often there is more than one way
to get to the same result, e.g. with another tool or another ingredient, each with its own
skills: these are the step's `ways`. All ways of a step give the same result.

```json
{
	"result": {"item": "stabilized", "ql": {"sameAs": "target"}},
	"ways": [
		{
			"source": {"item": "fragment", "consumed": true},
			"target": {"item": "activated", "consumed": true}
		},
		{
			"source": {"item": "chip", "consumed": true},
			"target": {"item": "activated", "consumed": true}
		}
	]
}
```

| Field | | |
|---|---|---|
| `result` | required | `{"item": alias}`, optionally with `"ql": {"sameAs": "source"\|"target"}`: the result has the QL of that item |
| `ways` | required | The alternatives, at least one |
| `notes` | optional | AoXML |
| `times` | optional | How often the source is used on the same target, one after another (2 or more); one new source each time, the target and result stay one item |

```json
{"result": {"item": "excellent"}, "times": 9, "ways": [{
	"source": {"item": "tanned", "consumed": true},
	"target": {"item": "simple", "consumed": true}
}]}
```

A step can only use base items and the results of earlier steps; each result comes from
exactly one step.

### Ways

| Field | | |
|---|---|---|
| `source` | required | The item that is used, see "Uses" |
| `target` | required | The item it is used on |
| `skills` | optional | The skills needed, see "Skills" |
| `notes` | optional | AoXML |

An alternative ingredient ("a Notum Fragment or a Notum Chip") is a way of its own.

### Uses

`source` and `target` name the item and say whether the combine uses it up:

```json
"source": {"item": "screwdriver", "consumed": false}
```

| Field | | |
|---|---|---|
| `item` | required | An alias from `items` |
| `consumed` | required | `true` if the item is gone after the combine, `false` if it is kept (a tool) |
| `minQl` | optional | The lowest QL that works |
| `maxQl` | optional | The highest QL that works |

`consumed` has no default, so it cannot be forgotten.

`minQl` and `maxQl` are either an absolute QL, or a factor of the QL of the other item of the
combine:

```json
"source": {"item": "serum", "consumed": true, "minQl": {"factor": 0.6, "of": "target"}}
```

The serum has to be at least 0.6 × the QL of the target. A rule of the source refers to the
target and the other way round.

### Skills

Each skill is given by its skill ID of the game (the values of `Nadybot\Core\Types\Skill`,
e.g. 125 Mechanical Engineering, 126 Electrical Engineering, 158 Weapon Smithing,
161 Computer Literacy), with a fixed value or as a factor of the QL of the source or target:

```json
"skills": [
	{"skillId": 125, "factor": 4.5, "of": "target"},
	{"skillId": 161, "value": 1250}
]
```

| Field | | |
|---|---|---|
| `skillId` | required | A skill ID that `Skill` knows |
| `value` | either this | The skill value needed |
| `factor`, `of` | or both of these | The value is `factor` × the QL of `of` (`source` or `target`) |

A skill with neither `value` nor `factor` is needed, but it is unknown how much:
`{"skillId": 160}`.

No `skills` field means the skills are unknown; `"skills": []` means no skill is needed.

## Notes

`notes` on the recipe, a step or a way are AoXML (see the AOMarkup library's
`docs/AoXML.md`), so they can link items and commands:

```json
"notes": "Check the QL with a <item id=\"87814\" ql=\"100\">Hacker Tool</item>, see <cmd>recipe 51</cmd>."
```

Notes have to parse without a single warning.

## What is needed

The bot derives the ingredients (`Format\NeededItems`):

- An item is needed if a step uses it as source or target and no step has it as its result.
- An item that every way of a step uses is required; an item that only some ways use is an
  alternative of that step.
- A step is done once, or as often as later steps use up its result: a result that two
  steps consume is made twice, a result that a step with `times: 9` consumes is made nine
  times, and the amounts multiply down the chain.
- The amount of a needed item is the number of times a step that consumes it is done
  (with `times` for a source); an item that no use consumes (a tool) is needed once,
  however many steps use it.

## Checks

On top of the schema, the parser checks:

- every alias that a step names is in `items`, and every item is used,
- a result comes from one step only and is not used by that step or an earlier one,
- `minQl` ≤ `maxQl` where both are absolute,
- a QL rule of a use refers to the other item of the combine,
- the skill IDs are known,
- the notes are valid AoXML,
- `times` is a whole number of 2 or more, `partOf` a recipe ID.

When all files are read, the bot checks that every `partOf` names a meta recipe, that
meta recipes have parts and that no recipe is part of itself; a problem is logged as an error.

`RecipeItemChecker` checks against the item database that the low ID exists, the high ID
belongs to it, and the QLs are within the item's QL range.

## In the bot

- Recipes are `recipes/<id>.json`; the number is the recipe's ID (`!recipe 779`), so it never
  changes once a recipe is published. One file is one recipe with one final product: a
  process that ends in one of several products is one recipe per product, grouped by a
  meta recipe. `!recipe <meta id>` lists its parts; a part shows the meta recipe it
  belongs to.
- The bot reads new and changed files when it connects and after an item import, into the
  shared table `recipes` (the JSON as it is, `format` = `json` or `meta`, `part_of`, and
  `search`: the name and the item names in lower case). A file that does not follow the format is logged as an
  error and skipped; items that are not in the item database are logged as a warning, the
  recipe is stored anyway and shows them as "Item not in game!".
- The table `recipe_items` lists the low and high ID of every item with its role
  (`needed`, `intermediate`, `result`); a dragged item finds the recipes through it.
- A word search looks in `search`: every word has to be in the name or in an item name.

## Item sources

Where to get an item is kept in one file for all recipes, by item. Whether an item can be
made is not entered: it follows from the recipes that have it as a result.

Schema: [`item_sources.schema.json`](../item_sources.schema.json).

```json
[
	{
		"item": {"lowId": 150922, "highId": 150922},
		"sources": [
			{"type": "shop", "name": "Basic Tradeskill Store", "minQl": 1, "maxQl": 200}
		]
	},
	{
		"item": {"lowId": 136624, "highId": 136625},
		"sources": [
			{"type": "drop", "mob": "Many mobs"},
			{"type": "other", "text": "Get them from <cmd>recipe 102</cmd>."}
		]
	}
]
```

Each source has a `type`, optionally `minQl` and `maxQl` (the QLs one gets there), and
fields by type:

| `type` | required | optional |
|---|---|---|
| `shop` | `name` (the shop) | `playfield` |
| `drop` | `mob` | `playfield` |
| `quest` | `name` (the quest) | `playfield` |
| `dungeon` | `name` (the dungeon) | `playfield` |
| `other` | `text` (AoXML) | |
