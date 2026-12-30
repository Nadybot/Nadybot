---
name: module-tests
description: Run Nadybot's module-level integration tests (the bot's --test-run mode) whenever files of a module were touched, e.g. src/Modules/*_MODULE/** or src/Core/Modules/**/*. Select tests per module with --test-file, derive a test config whose SQLite database lives in a temporary directory and is fresh on every run. Also use when writing or editing YAML test files in a module's Tests/ directory.
---

# Module tests (bot test mode)

Nadybot has functional tests executed by the bot itself: modules mark their test directory
with `#[NCA\HasTests]`, tests are YAML files pairing chat commands with the regular
expressions their output must match, in `Tests/` next to the controller
(`src/Modules/…_MODULE/Tests/*.yaml`, `src/Core/Modules/…/Tests/*.yaml`).

## Goal

- Whenever your change touches files of a module, run the tests of exactly that module and
  make them pass before finishing. Select them with `--test-file=<yaml>`, one flag per YAML
  file in that module's `Tests/` directory (all of them, including any you added or
  edited). Never run the full suite for a single-module change: touching RAID_MODULE must
  not run RAFFLE_MODULE or any other module's tests.
- A module without a `Tests/` directory has no such tests; just run `composer test`.
  If instead you touch `src/Core/` or code shared between modules, run the full battery:
  no `--test-file` flags at all.

## Command shape

Options first, the config file last (like CI does):

```
php main.php --test-run --test-show-errors-only [--test-file=...] <config>
```

- Exit code 0 = everything passed, 1 = failures, parse errors or a missing test file.
- `--test-file` paths are relative to the repo root (`src/...`) and may be repeated;
  a typo aborts the run loudly, which is the point.

## Derived config with a temporary database and web UI

Never reuse an existing config for this: their databases are live or shared state, and
the test runner requires fresh state — after every test collection it aborts when the
`members` or `alts` tables are not empty, and tests assume default settings and empty
counters. So derive one yourself, if in doubt on every run:

1. `TMP=$(mktemp -d)`, `mkdir "$TMP/html"`, and put derived config, database and web UI into it.
2. Copy a working config there, e.g. `cp conf/configtest.php "$TMP/test.php"`. Keep
   `[main]` (login/password/character), the super admins and the module paths from the
   base config: before testing, the bot really logs into the AO chat server and executes
   commands as `super_admins[0]` (must exist on that server).
3. Point only the database into the temp dir, as sqlite:
   PHP `$vars`: `$vars['DB Type'] = 'sqlite'; $vars['DB Host'] = "$TMP";`
   and `$vars['DB Name'] = 'nadybot-test.db';`
   TOML `[database]`: `type = "sqlite"`, `host = "$TMP"`, `name = "nadybot-test.db"`.
   The database must always be fresh, that is what the temp dir is for.
4. Point the directory of the web UI there, too: the tests of WEBSERVER_MODULE run
   `!webui uninstall`, which deletes the installed UI from the configured directory.
   PHP: `$vars['htmlfolder'] = "$TMP/html/";`, TOML `[paths]`: `html = "$TMP/html/"`.
5. Run it: `ls <module>/Tests/*.yaml` to find the files, then
   `php main.php --test-run --test-show-errors-only \
     --test-file=src/Modules/RAID_MODULE/Tests/raid_module.yaml "$TMP/test.php"`

## Requirements and pitfalls

- PHP with `ext-yaml`; without it testing mode aborts with "missing requirements".
- On a fresh database the first start imports item data before testing (network and a few
  minutes, same as CI with a fresh config).
- The recipe data is not part of the bot (see `RECIPE_MODULE/docs/RecipeData.md`): the
  recipe tests need an export. Set `NADYBOT_RECIPE_DATA` to a local one built from the
  data repository next to the bot, so no network and no published data is needed:
  `php ../Recipes/bin/build.php --dimension 5`, then run the tests with
  `NADYBOT_RECIPE_DATA=$PWD/../Recipes/dist/rk5-recipes.json` in the environment. Without
  it, the bot imports the export of its `recipe_data_url`.
- Never point the tests at a production config or the bot's own database.
- A failing test prints its name, the unfound `expect` (or found `unexpected`) pattern and
  the output it failed on; fix the code, not the expectation, unless the behavior changed
  on purpose.
