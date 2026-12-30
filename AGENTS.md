# Nadybot – notes for coding agents

Nadybot is a chat bot for Anarchy Online: PHP >= 8.3, namespace `Nadybot\`, asynchronous
(Revolt event loop, amphp); no blocking I/O.

## Output: AOMarkup
Output is moving from BBML strings to AOMarkup (`nadybot/aomarkup`, namespace `AO\Markup`),
a separate, bot-agnostic library that parses AoXML into a document tree and exports it to
the game (AOML), console (ANSI), web UI, Discord and relays.

- Read before touching output, in `vendor/nadybot/aomarkup/`: `docs/Nadybot.md` (how Nadybot
  uses the library), `docs/Builder.md` (building documents in code), `docs/AoXML.md` (the
  format); real examples in `tests/Samples/`.
- The Nadybot side is `Nadybot\Core\Markup` (`src/Core/Markup.php`, `src/Core/Markup/`): it
  builds the `RenderContext` from settings and exports for each sink.
- Modules build documents with the builder (`use AO\Markup\Build as B;`), or `B::format()`
  for one-liners. BBML strings still work and are imported at the sink. Modules do not
  paginate; they give `<pagebreak/>` hints, the sink splits by its own limits.
- Something the core elements only imitate (a meaning of its own, decoration, a look per
  target) becomes a widget of our own: when and how is in the `aoxml-widgets` skill
  (`.agents/skills/aoxml-widgets/`).
- What players type is escaped; the type of a command's parameter decides what the handler
  gets (`string` is readable text, `InlineContent` keeps items, `PCommandLine` is a command to run).
  Never decode it yourself, and never read it as markup: see the `command-parameters` skill.
- Migration status (converted, in progress, deferred — the canonical list, replacing any
  hand-written module lists) is tracked in `.agents/skills/aoxml-conversion/PROGRESS.md`.
  Use a module from "Done" there as conversion reference, and update the file whenever a
  conversion round finishes or something gets deferred.

## vendor/ is read-only
- Never change anything under `vendor/`, not with edit tools and not from the shell.
  `vendor/nadybot/aomarkup` may be a symlink to the library's own repository, so a change
  there changes the library itself.
- If AOMarkup lacks something (a builder method, an exporter option) or behaves wrongly,
  stop and describe it instead: what is missing, a code example of how Nadybot would use it,
  and the output you expect. The library is changed in its own project.
- Do not run `composer install` or `composer update` without asking: they replace that
  symlink. Never delete anything under `vendor/nadybot/aomarkup`.

## Checks
- `composer test` (`src/Scripts/tests.sh`): PHPUnit, Psalm, PHPStan, phpcs, php-cs-fixer,
  mago, and codespell/vale/spectral
  if installed. phpcs, php-cs-fixer and codespell only check staged files (`git diff --cached`).
- The recipe data is not part of the bot, but in its own repository, `Nadybot/Recipes`
  (`RECIPE_MODULE/docs/RecipeData.md`), which publishes one export per server on
  <https://nadybot.github.io/Recipes/>; a bot reads its export from the default
  `recipe_data_url`. Unit tests that need the raw data (recipe files, schemas) read the
  checkout named by `NADYBOT_RECIPES_DIR` and are skipped without it; bot tests take an
  export named by `NADYBOT_RECIPE_DATA`, and CI builds it from its own checkout of
  Nadybot/Recipes (see the `module-tests` skill). Never hardcode a path to the recipe
  data anywhere in the code: it comes from an environment variable, and at runtime from
  the `recipe_data_url` setting.
- Style: `vendor/bin/php-cs-fixer.phar fix` (`.php-cs-fixer.dist.php`, nadystyle); tabs.

## Tool output
Bash results are what fills the context of an agent: a session spent most of it on tool
output. Keep them small:
- Know how big a result will be before you run a command; pipe through `grep`, `head` or
  `tail`, or narrow it with `sed -n` line ranges instead of printing whole files/diffs.
- Prefer the Read tool over `cat` for files, and read large ones in parts (`offset`/`limit`).
- The same goes for loops that repeat a command: run them once with `head -3` to see the
  shape of the output, then narrow the real run.

## Module tests (bot test mode)
Nadybot also has functional tests run by the bot itself, in modules' `Tests/` YAML files.
- If your change touches files of a module, the tests of exactly that module must pass
  before finishing. Run them selectively, never the full suite for a single-module change;
  if you touch `src/Core/` or shared code instead, run the full battery.
- Never run them against a reused database: tests need a derived config whose SQLite
  database sits in a temporary directory and is fresh on every run.

The exact workflow (test discovery, `--test-file` selection, command shape, derived config
with the temp database) is in the `module-tests` skill at `.agents/skills/module-tests/` —
load it (`@module-tests`) before running any bot tests.

## Plans and decisions
- Plans, design decisions and open questions of ongoing work live in `.agents/plans/`,
  one file per topic, never in an agent's local memory. How a plan file is laid out is in
  `.agents/plans/README.md`.
- Before working on a topic, read its plan; update it whenever a decision is made or a
  step is done. Finished plans move their lasting content into the specs and are deleted.

## Conventions
- Code, comments, docs and commit messages in English.
- A module's `README.aoxml` is what players see with `!config <MODULE>`: write it for
  players, never put developer notes there. Those go into docblocks or docs.
- No commits, all commits are done by a real person
- If a class gets a dependency injected (`#[NCA\Inject]`) at all, inject every
  dependency it needs; do not mix injection with lookups through
  `Registry::getInstance()`. If some classes still use `getInstance()` while others
  inject the same service, follow the injecting style when you touch them.
- If you write a method that can be tested with unit tests: write unit tests
- If you modify a method that can be tested with unit tests, but doesn't have any: write unit tests
- If you encounter something that might be worth being a new skill, clarify if you should create a new skill
