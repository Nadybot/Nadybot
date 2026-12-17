# !arulsaba with the recipe renderer

Status: in progress (implemented; the item data update is pending)

## Goal
`!arulsaba` still writes BBML by hand (`ArulSabaController`, ~560 lines): its own ingredient
list, its own step lines, its own image setting. It becomes a recipe that the command builds
from the kind, the number of gems and the side, like `!discrecipe` builds recipe 45, and
`RecipeRenderer` shows it with the player's preferences (`recipe-player-rendering.md`).

## What exists
- `arulsaba.csv` (10 kinds: name, lesser/regular prefix, buffs), `arulsaba_buffs.csv`
  (left/right bracelet per kind and minimum level), `ingredient.csv` (only used here: names,
  IDs and "where" of the ingredients).
- Recipe 25 "Bracelet of Arul Saba": items and notes, no steps; points to `!arulsaba`.
- The steps, hard-coded: balance the blueprint (Balance Adjuster + Unbalanced Bracelet
  Blueprints, ME 3×, EE 3.2×); per gem one Bracelet Circuitry (furnace + ingot = Liquid Silver
  ME 3×; Wire Drawing Machine + Liquid Silver = Silver Filigree Wire ME 4.5×; Nano Circuitry
  Wire + it = Silver Nano Circuitry Filigree Wire ME 4×, AGI 1.7×; Screwdriver + Robot Junk =
  Nano Sensor; Nano Circuitry Wire + it = Interfaced Nano Sensor ME 3.5×, EE 4.25×; + the
  filigree wire = Bracelet Circuitry ME 4.25×, EE 4.8×, AGI 1.8×); per gem a socket
  (circuitry + bracelet = Unfinished Bracelet, ME 4×, EE 4.2×); silver coating (Liquid
  Silver + Unfinished Bracelet = Bracelet of Arul Saba); per gem the gem (fixed ME/EE per
  grade). Blueprint QL by number of gems: 80, 80, 110, 150, 180, 200; ingot ≥ 70 %, Robot
  Junk ≥ 53 %, wire ≥ 35 % of it.
- The format already covers the repeats: a step runs as often as its results are needed
  (`NeededItems::runs()`), so the circuitry chain runs once per gem and Liquid Silver once
  more for the coating, and the Ingredients count it.

## Missing items
Not in the item database (items.aobots.org, rk5): the Balanced Bracelet Blueprints
(150857–150866), the Unfinished Bracelets (all but 150817) and the uncoated Bracelets of Arul
Saba (all but 150850). Today's code clones a known item and renames it; the renderer shows
them as `Item {id} (Item not in game!)` (F21.3).

## Decisions
- **2026-12-17** Missing items are fixed in the item data (Mark updates items.aobots.org from
  an export of `aoitems.db`, where all 48 are present); no fallback file in the bot.
- **2026-12-17** No step groups: the steps of `!arulsaba` are shown like every recipe, the
  repeats as runs ("5×").
- **2026-12-17** `arulsaba_show_images` goes (`recipe-steps` replaces it); the "where" of
  `ingredient.csv` moves into `item_sources.json`; `ingredient.csv`, `Ingredient` and
  `Ingredients` go. The overview and the window of a kind are converted as they are.

- **2026-12-17** Item IDs: the Balanced Bracelet Blueprints follow the descriptions in
  `aoitems.db` (the old code linked wrong ones for 1 gem); the Unfinished Bracelets that have
  all their circuitry follow `islot` (4096 left, 1024 right, like the finished bracelets);
  the half-finished ones (`islot` 0, two per stage) keep the old mapping, nothing tells them
  apart.
- **2026-12-17** The Balance Adjuster and the Nano Circuitry Wire are used up. The QL rules
  are derived from the old minimum QLs (ingot 70 %, Robot Junk 53 %, wire 35 % of the
  blueprints): circuitry and Liquid Silver at least 70 % of the bracelet, Interfaced Nano
  Sensor 75 % of the filigree wire, Nano Circuitry Wire 50 %, Wire Drawing Machine 30 %.

## Open questions
- Mark: update items.aobots.org with the 48 items from `aoitems.db`; until then the module
  tests do not check them.

## Steps
- [x] 1. Answers to Q1–Q3.
- [x] 1b. Spec section for `!arulsaba` in `RecipeDisplay.md`.
- [x] 2. `ArulSabaRecipe` (builds the definition) with unit tests; controller converted.
- [x] 3. Module tests (RECIPE), PROGRESS.md.
- [ ] 4. After the item data update: module tests that check the intermediate items, then
  move the lasting content into the spec and delete this plan.
