# Recipe data in its own repository

Status: in progress

## Goal

The recipes move out of the bot into their own repository, `Nadybot/Recipes` on GitHub, checked
out next to the bot as `../Recipes`. A build there makes one complete export per server and
publishes it on GitHub Pages; the bot imports the export of its dimension like the item data.
A server whose recipes differ gets its own deviations in that repository, without a change to
the bot.

## Decisions

- **2026-12-23** No path to the data repository is hardcoded in the bot code, not even a
  fallback, never. Recipe content reaches the tests over `NADYBOT_RECIPES_DIR` (unit tests)
  and `NADYBOT_RECIPE_DATA` (bot tests), the bot over the `recipe_data_url` setting; only
  CI names its own checkout (`Recipes/` after `actions/checkout` of `Nadybot/Recipes`)
  when it builds the export the tests run against. Without `NADYBOT_RECIPES_DIR` the
  recipe-content unit tests are skipped.
- **2026-12-23** The format gained `result.ql.bump` (commit `c038dad`), and consumers
  ignore unknown fields: an added optional field never raises `format`, only a change a
  consumer would read wrong does. The bot's parser copy is lenient because of it and takes
  the bump; only the data repository's own parser stays strict (typo protection).
- **2026-12-23** The bot shows the bump with the ID cap: a result of a combine always has
  one fixed lowId/highId pair, so a bumped result can never leave the QL range of that
  pair (pair QL 1-200, base 199 → at most QL 200). *Why:* how high the bump actually goes
  depends on the player's skill, which the bot does not know; the caps it can compute are
  the pair's row and `maxBump`.
- **2026-12-23** `QlResolver` and `QlRanges::narrow` do not resolve the bump: the QL of
  `!recipe <id> <ql>` stays the base QL of the combine, and the bump is shown as extra
  information, never resolved backwards.
- **2026-12-22** The recipes live in their own repository, `Nadybot/Recipes`.
- **2026-12-22** A recipe that does not exist on the bot's server is not shown.
- **2026-12-22** The server Lost Eden (dimension 7) has nothing to do with the Lost Eden
  expansion. Every recipe there is today applies on every server, so the export of 7 is the
  base as it is; a `dimensions/7/` directory replaces that when its recipes diverge.
- **2026-12-22** The bot already loads one export per server, `rk{dimension}-recipes.json`.
  When a server diverges later, only the data repository changes.
- **2026-12-22** New data is looked for like the item data: at start only when no recipes are
  loaded yet, then every 24 hours and with `!recipeupdate [force]`.
- **2026-12-22** The exports are hosted on GitHub Pages, not by a worker that checks them out
  somewhere. *Why:* no worker, server or deploy secret to run; free for a public repository;
  the bot only knows a URL, so another host later is only another default URL.
- **2026-12-22** The repository is standalone: its own parser is what the format means, no
  file of the bot is used. *Why:* the recipes are not only for Nadybot; a versioned format
  (`format` in the export) is the contract, and consumers keep their data when a format is
  too new for them. The bot keeps its own copy of the parser; a change of the format belongs
  in Nadybot/Recipes first.

## Layout of Nadybot/Recipes

```text
recipes/<id>.json                 the base, what applies on the servers without deviations
item_sources.json                 the item sources of the base
dimensions/<n>/recipes/<id>.json   replaces a recipe of the base, or adds one that only exists there
dimensions/<n>/item_sources.json  entries that replace or add, by low ID
dimensions/<n>/hidden.json         [id, …]: recipes of the base that do not exist there
recipe.schema.json, item_sources.schema.json, docs/RecipeFormat.md
format.php, Format/CompactJson.php, tests/
build.php                         dist/rk<n>-recipes.json, .version and SHA256SUMS
.github/workflows/pages.yml       build and publish on a push to main
```

- `build.php` builds `rk4`, `rk5` and `rk6` from the base. An export for another server is
  built only when `dimensions/<n>/` exists: the base with that server's deviations.
- An export is complete, so a recipe missing from it is gone after the import:
  `{"format": 1, "version": …, "recipes": {"<id>": <recipe file>, …}, "item_sources": […]}`.
- The version is the commit the export was built from, as its UTC time and short hash
  (`20261222143721-f32b071`), so two versions are easy to put in order. The bot only
  compares versions: any difference means a new import, so an older export can be imported
  on purpose.
- The build fails when a hidden recipe does not exist, when a `partOf` or a
  `<cmd>recipe N</cmd>` in notes points to a recipe missing from the export, or when a
  deviation does not follow the schema and the parser.

## In the bot

- `RecipeSchemaTest` keeps checking that the schemas of Nadybot/Recipes agree with the bot's
  skills and playfields, reading them from `../Recipes`.
- `RecipeDataController` imports the export like `ItemDataController` does the item data:
  settings `recipe_data_url` (default `https://nadybot.github.io/Recipes/rk{dimension}-recipes.json`),
  `recipe_data_version` and `recipe_data_source`; `!recipeupdate [force]` for admins. A
  `recipe_data_url` that is no URL is a local path to an export.
- `RecipeImporter` replaces the recipe tables in one transaction, the old data stays on error.
  The table `recipes` keeps the recipe itself in `definition`.
- In a test run, the export the tests run against comes from the environment variable
  `NADYBOT_RECIPE_DATA` (a file built locally), so they need no published data.
- Bot tests that need recipe content read it from `../Recipes` (`NADYBOT_RECIPES_DIR`) and are
  skipped without it.
- The format, its parser, the layout tool and the tests of the data are only in
  Nadybot/Recipes now. Its `composer.json` needs `nadybot/aomarkup` (the AoXML of the notes)
  and `thecodingmachine/safe`; the copied classes are `src/Format/`, `src/Types/` and
  `src/Json/JsonElementSplitter.php`.

## Open questions

- GitHub Pages of a repository is served at `https://<owner>.github.io/<repo>/`; whether the
  organization has a pages site of its own that changes this is checked after the first
  publish. `recipe_data_url` defaults to that URL, so Pages has to be switched on in the
  settings of Nadybot/Recipes before bots find data there.
- **2026-12-23** The import streams its rows into the database while it reads
  (`RecipeImport::readExport(…, ItemRowSink $sink, …)`, the sink is the item data's
  `DBRowSink` under a `TimingSink` for the insert phase of the log): of the raw data, only
  the split's map of recipes by ID stays in memory as a whole (~5 MB, the source of the
  `definition` column and of the item lookup). The parsed definition of a recipe is used to
  build its rows and discarded after it; the checks of the meta recipes run on its
  `id -> partOf` map. POC in `/tmp/recipe-streaming-poc/`: 26.0 MB -> 4.2 MB for the
  import peak in the lab, `-84%`, same runtime (no JSONL, SHA256SUMS kept, both with no
  memory effect). Measured in the bot: `memory 16.0 MB` (was 34.0), module tests. The rest is the split map and the item snapshot; the split-map could go with a generator split and two passes, held until the item lookups need it for later.
- The bot's module tests run against the recipe data only in the CI of the bot (it checks
  Nadybot/Recipes out and builds an export). A push to Nadybot/Recipes alone does not run
  them, and the CI of Nadybot/Recipes cannot: the bot's tests need its secret config.

## Steps

- [x] 1. Data repository: the files, `build.php`, deviations, tests, workflows
  (uncommitted, in `../Recipes`; the files of the bot are copies there, see 4)
- [x] 2. Bot: `ExportDownloader`, `RecipeImporter`, migration, `RecipeDataController`
- [x] 3. Bot: `RecipeController` reads from the table, tests, CI, docs
- [x] 4. Remove the recipe files, the schemas, the stale RecipeFormat.md copy and the
      layout skill from the bot (2026-12-23, 1,628 recipes, `item_sources.json`, both
      `*.schema.json`, `docs/RecipeFormat.md`, `.agents/skills/recipe-json`); the layout
      check had already left `tests.sh` with 3. The publishing of Nadybot/Recipes and
      GitHub Pages remains below.
- [ ] 5. Publish
      Nadybot/Recipes on GitHub with Pages as the source; the maintainer commits and pushes
