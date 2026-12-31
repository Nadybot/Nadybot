# Recipe data

The recipes (`!recipe`) are no files of the bot. They live in their own repository,
[Nadybot/Recipes](https://github.com/Nadybot/Recipes), which holds the recipe files, the
format of a recipe ([`docs/RecipeFormat.md`](https://github.com/Nadybot/Recipes/blob/main/docs/RecipeFormat.md))
and the item sources, and publishes one complete export per server on GitHub Pages. The
bot imports the export of its dimension like it imports the item data
(`ITEMS_MODULE/docs/ItemDataFormat.md`).

A server whose recipes differ keeps its deviations in that repository
(`dimensions/<dimension>/`), so the bot needs no change when a server diverges: it just
imports another export.

## The export

```json
{
	"format": 1,
	"version": "2026.12.22.1",
	"recipes": {"779": { …the recipe file… }, …},
	"item_sources": [ …the entries of item_sources.json… ]
}
```

| Field | | |
|---|---|---|
| `format` | required | `1`: the version of this layout. A bot refuses an export with a format it does not know |
| `version` | required | Names the data: the commit it was built from, as its UTC time and short hash (`20261222143721-f32b071`) |
| `recipes` | required | The recipes by ID; the ID is the file's number (`!recipe 779`) |
| `item_sources` | optional | Where to get the items, the entries of `item_sources.json` |

An export is complete: it replaces everything that was stored, so a recipe that is not
in it does not exist on that server.

## The URL

The bot looks for the export at `recipe_data_url`, by default
`https://nadybot.github.io/Recipes/rk{dimension}-recipes.json`; `{dimension}` is the
dimension of the bot. The URL settings for the item data work the same way.

Two more files are read next to the export, when the host serves them:

- `<export>.version`, the version of the export in a plain text file. It is what the bot
  fetches to tell whether its data is up to date, so it does not have to download the
  export for that.
- `SHA256SUMS`, the checksums of the export and of its `.version` file in the format of
  `sha256sum(1)`. A mismatch aborts the import with an error; a host not serving the sums
  file is logged as a warning.

A `recipe_data_url` that is no URL is a local file, e.g. a built export of a checkout of
the repository. That is what the tests use, and a bot whose data must not come from
the web.

## Import

The bot imports the recipe data when it connects and has no recipes yet (after the item
data, because the import checks the items of the recipes), then checks once a day
whether the version changed. `!recipeupdate` imports a new version, `!recipeupdate force`
imports even when the version is the same. Both are for admins.

- The version and the URL of the imported data are the settings `recipe_data_version` and
  `recipe_data_source`.
- The tables `recipes`, `recipe_items`, `recipe_terms` and `recipe_item_sources` are
  replaced in one transaction: if the import fails, the old data stays.
- A recipe that does not follow the format is logged as an error and left out, the
  others are stored. Items that are not in the item database are logged as a warning;
  the recipe is stored anyway and shows them as "Item not in game!".
- Meta recipes are checked: a part of a recipe that is no meta recipe, a meta recipe
  without parts and items, and a recipe that is part of itself are logged as errors.
- The import keeps its memory bounded by streaming: it splits the export without holding
  it whole, writes every recipe's rows to the sink while it reads, and keeps of the raw
  data only the split's map of recipes by ID (~5 MB, the source of the `definition`
  column and of the item lookup). A fresh import of 1,628 recipes takes ~20 MB.

The bot's recipe tests run in the CI of the bot, not in CI of Nadybot/Recipes: they need
the bot's secret config, so a push to Nadybot/Recipes alone does not run them.

## In the bot

- One recipe is one recipe with one final product: a process that ends in one of several
  products is one recipe per product, grouped by a meta recipe. `!recipe <meta id>` lists
  its parts; a part shows the meta recipe it belongs to.
- The shared table `recipes` keeps a recipe whole: what a search and a list of recipes
  need — `name`, `author`, `meta` (a meta recipe), `complete` (the recipe leaves nothing
  open, see below) and `part_of` — and the recipe itself in `definition`. Showing a
  recipe parses `definition`.
- The table `recipe_items` has one row per item and role of a recipe (`needed`,
  `intermediate`, `result`, and `related` for the items of a meta recipe): the item's
  `lowId` (the `lowid` of its row in the item database) and its QL range in the recipe
  (`ql`, or `minQl` to `maxQl`). Aliases of one item with the same role share one row,
  from their lowest to their highest QL. The families of the items are not stored: a
  search looks them up in the item database, so they follow every item import.
- The table `recipe_terms` has the names of the objects and NPCs of a recipe.
- A dragged item finds every recipe that has an item of its family; where the dragged QL
  fits none of the recipe's QL ranges, the hit says which QLs it needs
  (RecipeDisplay.md, S1-S5).
- A word search is case-insensitive and looks for parts of words: every word has to be in
  the recipe's name, the name of one of its objects or NPCs, the name of one of its items,
  or the name of a family of one of its items or of a member of that family. A word
  starting with `-` must be in none of them.
- A QL range that reaches the highest QL the item (or its family) exists in is shown
  open-ended, "QL 100+" instead of "QL 100-300"; "QL 20-50" stays where the range ends
  below it.
- Inside a step an item with a QL range is linked in its lowest QL, among the ingredients
  and as the final result in its highest. A use with absolute QL limits shows them instead
  of the item's QL range and links the lowest QL that is enough (or the highest, if there
  is only `maxQl`), even for an item spanning its family: "Disturbed Sequence of Novictum
  (QL 125+)". The ingredients show such limits, too, when all uses of the item have the
  same ones, so an item reads the same in both. A limit of exactly the QL of the other side
  reads "at least the QL of the source".
- `!recipe <id> <ql>` shows a recipe for that QL of its final product, with the QLs and
  skill values that follow from it. They are worked out back from the last step: a result
  with `sameAs` passes its QL on to that source or target, a use whose `minQl` is relative to
  the other side needs the lowest QL that is enough (never below the item's QL range), a use
  of `"ql": "any"` whose QL follows from nothing else needs the lowest QL of the item's range,
  as the lowest that is enough, and items with a fixed `ql` keep it.
  A recipe whose final products exist in one single QL is always shown for that QL, also
  without `<ql>`, but without the QL in the title.
  Skills (`factor` × QL) are rounded up, `minQl` and `maxQl` limits down, like the game does:
  25% of QL 90 are QL 22+;
  a QL that is only the lowest that is enough is shown as "QL 24+", one of an item of which
  any QL works as "any QL".
- A result with `sameAs` is made in the QL of that source or target, so that side is
  needed in the QL the result is needed in. If the result is only needed in a lowest QL
  ("QL 179+"), because a later step takes it in that QL or higher, the side is only needed
  in that lowest QL, too: a higher side makes a higher result, and that is enough as well.

  Example, `!discrecipe` for a nano of QL 179: the Prepared Program Crystal needs at least the QL of the Programmed
  Photon Particle Emitter, "QL 179+". It is made in the QL of the Program Crystal, so the
  Program Crystal is needed in "QL 179+", and the same goes back along the chain for the
  Pure Carbon Crystal, the Carbonrich Ore and the Mineral Rock.
  A step with a skill or QL limit relative to an item whose QL follows from nothing shows a
  warning that its QLs cannot be computed, and keeps the relative values; an item needed in
  a QL outside its range is a warning, too. A QL the final product does not exist in is
  refused.
- With the setting `always_check_recipes` on, a recipe flags what it leaves open, in red:
  `(QL ???)` after a use of an item whose QL is unknown and after it in the
  ingredients, `Skills: ???` for a way without `skills`, and `???` after a skill without
  `value` or `factor`. Search results and the parts of a meta recipe add `(incomplete)`
  after such a recipe; whether it leaves something open is checked when it is imported
  (`recipes.complete`).
