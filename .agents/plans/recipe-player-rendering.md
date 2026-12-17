# Recipe display per player

Status: in progress (step 4)

## Goal

Every player (a main and its confirmed alts, not a single character) can choose how
recipes look: the layout of the steps, text or icons for items, whether limits are shown,
how skills and used-up items are marked. The bot's defaults look exactly like the recipes
today. This comes before converting `!arulsaba`, which then uses the new layouts.

## Decisions

### Storage: preferences (Core)

- **2026-12-16** The values are stored in the existing `preferences` table (`sender`,
  `name`, `value`). No new table, no new column.
- **2026-12-16** Preferences are registered with `NCA\Preference(name:, perCharacter:)`;
  `perCharacter` is required, so every new preference decides consciously.
  *Why not a column:* whether a key is per character is a property of the key, not of a
  stored value; a column would repeat it in every row.
- **2026-12-16** On a setting property, the setting is the bot's default of the
  preference, and the setting's attribute (`Options`, `Number`, …) gives the allowed values:
  ```php
  #[
  	NCA\Setting\Options(options: ['horizontal', 'vertical']),
  	NCA\Preference(name: 'recipe-layout', perCharacter: false),
  ] public string $recipeLayout = 'horizontal';
  ```
  A preference without a bot default is registered on the class (repeatable):
  `#[NCA\Preference(name: 'reminder-format', perCharacter: false)] class NotesController …`
- **2026-12-16** Names: settings in snake_case (`recipe_layout`), preferences in
  kebab-case (`recipe-layout`).
- **2026-12-16** The existing snake_case keys are renamed to kebab-case with a migration,
  for consistency: `reminder_format`, `logon_msg`, `logoff_msg` and `help_legend`
  (migration `RenameToKebabCase`). `massmsgs`, `massinvites` and `gauntlet` are already
  kebab-case and stay. Every existing key is registered now: `reminder-format` per player,
  all others per character.
- **2026-12-16** Unregistered keys count as per character and are never moved.
- **2026-12-16** Per-player preferences (`perCharacter: false`) are read and written for
  the main (`getMainOf()`). `Preferences::get()` gives the player's value, else the
  setting's value, else `null`. No in-memory cache: they are read on every call.
- **2026-12-16** When an alt is added or the main changes (`!altsetmain`), every
  per-player entry of the alt moves to the main if the main has none for that key; the
  alt's entry is then deleted. NOTES (`reminder-format`) moves to this mechanism and loses
  its own event handler.
- **2026-12-16** Changing `perCharacter` of an existing key later needs a one-off migration.

### Whose settings

- **2026-12-16** A reply is always rendered with the settings of the character who called
  the command, in every channel (org chat, private channel, tells, …). The controller reads
  them for `$context->char->name` and passes them to the `RecipeRenderer`; sinks know
  nothing about it.

### `!recipecfg`

- **2026-12-16** The preferences apply to `!recipe`, `!discrecipe` and `!filigree`, and
  later to `!arulsaba`; all of their windows link `!recipecfg` in the footer.
- **2026-12-16** There is no `recipe-overview`: a recipe window has items only in the
  Steps (`recipe-steps`) and in the Ingredients and You also need (`recipe-ingredients`).

- **2026-12-16** Without arguments: a popup with every `recipe-*` key, each option a
  clickable link, the current value marked, and whether it is the player's value or the
  bot's default. `!recipecfg <key> <value>` sets a value (checked against the setting's
  options), `!recipecfg reset` resets all of them.
- **2026-12-16** Every recipe window links it in a `<footer>`, e.g. "Use
  `!recipecfg` to tailor the display of recipes to your needs."

### Keys

- **2026-12-16** Every key also exists as a setting, which is the bot's default:

  | Preference | Values | Default |
  |---|---|---|
  | `recipe-layout` | `horizontal` \| `vertical` | `horizontal` |
  | `recipe-steps` | `text-only` \| `icon-left` \| `icon-above` \| `icon-only` | `text-only` |
  | `recipe-ingredients` | as `recipe-steps` | `text-only` |
  | `recipe-limits` | `show` \| `hide` | `show` |
  | `recipe-skills` | `detailed` \| `one-line` | `detailed` |
  | `recipe-consumed-style` | `none` \| `suffix-text` \| `parentheses` \| `prefix-symbol` \| `suffix-symbol` | `none` |
  | `recipe-not-consumed-style` | as `recipe-consumed-style` | `suffix-text` |

  With the defaults, recipes look exactly as today.

### Layout of a step

- **2026-12-16** Where something stands is fixed; only how it looks is configurable.
  "Step N" stays in both layouts.

  | | `horizontal` (today) | `vertical` (like the old recipes) |
  |---|---|---|
  | Items | `X + Y = Z` on one line | one item per line, `+` and `=` on lines between them |
  | Limits | own line below: `Source: QL at least …` | right behind the item, without `Source:` |
  | Skills `detailed` | below, as today | below the result |
  | Skills `one-line` | one line below: `ME 103–150 \| EE 80` | right of the result, on the same line |
  | Notes | last | last |

- **2026-12-16** The sign between ingredients and result is `=`.
- **2026-12-16** `one-line` shows the skills with their abbreviations, separated with
  ` | `: `Skills: ME 103-150 | EE 80`, `Skill: ME 507` for one skill. In `vertical`
  the line follows the result after ` - `.
- **2026-12-16** `recipe-limits: hide` hides the text of the rule; computed QLs stay at
  the item (`@ QL 37+`).

### Items

- **2026-12-16**

  | Display | Looks like |
  |---|---|
  | `text-only` | the name as a link, as today |
  | `icon-left` | icon and name on one line |
  | `icon-above` | the icon above the name; in `horizontal` the way becomes a `<table>` without border, a row of icons above a row of names; in lists two lines |
  | `icon-only` | the icon instead of the name; ` @ QL 10+` stays behind it |

  Every combination is allowed. An item without an icon, or not in the item database, is
  shown as text. The icons of all items of a recipe are read in one query, only when a
  display with icons is chosen.

### Used-up marks

- **2026-12-16** Marks are only shown in the Ingredients, as today.

- **2026-12-16** `recipe-consumed-mark` says which items are marked; the form is chosen per
  kind:

  | Form | not used up | used up |
  |---|---|---|
  | `suffix-text` | `Screwdriver (not used up)` | `Robot Junk (used up)` |
  | `parentheses` | `(Screwdriver)` | `(Robot Junk)` |
  | `prefix-symbol` | green `✓ Screwdriver` | red `✗ Robot Junk` |
  | `suffix-symbol` | green `Screwdriver ✓` | red `Robot Junk ✗` |

- **2026-12-17** Replaced (after testing in the game): three preferences for one mark are too
  many. `recipe-consumed-mark` is gone; each style has the value `none` for no mark
  (`recipe-consumed-style` defaults to `none`), and the refusal of two equal styles (then C9)
  is dropped: equal styles only mix up the two kinds with `parentheses`, the player's
  own choice.
- **2026-12-17** The old AO client cannot show `✓` and `✗`: the symbols are `<emoji>` with
  `√` and `×` as alternative text, like the success and error formats (F6.10).
- **2026-12-17** The values in `!recipecfg` are a `<choice inline>` (dropdowns in the web UI
  and Discord); the marks ` (your choice)` / ` (bot default)` are dropped, they told little
  (C3).

  No graphics (they look bad in the layout). `both` with the same form for both kinds is
  refused by `!recipecfg`, as nobody could tell them apart.

### Icons outside the game

- **2026-12-16** One setting `icon_website` in `Markup` (options auno and aogalaxy, default
  auno), used by `Markup::html()`; nothing calls it yet (the web UI does not use the HTML
  exporter), but the HTML is tested. Discord shows no inline images, so it needs none.

- **2026-12-16** For Discord and the web UI, a template setting for icon URLs, built like
  the item website settings (the console shows no images):
  `auno` (default, like the item links) `https://u2.auno.org/res/aoicons/{icon}.gif`,
  `aogalaxy` `https://icons.aogalaxy.com/{icon}.png`. `PlaceholderLinkResolver` gets the
  template as well.

### What AOMarkup needs (request to its own project)

- **2026-12-16** Implemented in AOMarkup (staged there, commit pending), as Mark decided:
  `<item icon="N" show="both|icon|text">`, in the builder
  `B::item(…, icon: 41157, show: ItemShow::Icon)` with the enum `AO\Markup\Node\ItemShow`
  (no strings); a new element `<icon id="N"/>` / `B::icon(N)`, an item icon of 48×48, not a
  link, nothing outside the game; every `rdb:` image counts as 48 px in the game renderer;
  `LinkResolver::iconUrl(int $icon): ?string` (a new interface method:
  `PlaceholderLinkResolver` must implement it as soon as vendor has it) and a third
  parameter `?string $iconTemplate` of `TemplateLinkResolver`; the BBML importer reads an
  rdb image at the start of an item link as its icon.
- **2026-12-16** An icon above an item (the row of icons in F4.13, `icon-above` in lists,
  F21.8) is always `<icon id="N"/>`, never a link: the item below it is the link.

- **2026-12-16** `<item>` gets `icon="41157"` (the rdb id, as in the item database) and
  `show="icon|text|both"`. The name is always the content, so targets without images show
  it. With `icon` and without `show`, `both` applies (icon left of the name, one link);
  `show="icon"` shows only the clickable icon.
- **2026-12-16** When measuring (tables), an item icon is 48 pixels wide; today an `<img>`
  counts as 0.
- **2026-12-16** `LinkResolver::iconUrl(int $icon): ?string` for the web UI and Discord.

## Open questions

- None at the moment.

## Steps

- [x] 1. Core: `NCA\Preference`, moving per-player values to the main, the setting as
  default; the migration renaming the old keys to kebab-case; unit tests; NOTES moved over; full module test battery (Core is touched).
- [x] 2. Specs: `RecipeDisplay.md` gets the layouts, item displays, marks and `!recipecfg`
  (agreed with Mark first).
- [x] 3. Request to the aomarkup session (via Herdr): AOMarkup aa07094, vendor updated.
- [ ] 4. `!recipecfg` and the `RecipeRenderer` changes: implemented (`RecipeConfigController`,
  `Display/`), waiting for review.
- [ ] 5. `!arulsaba` with the new layouts.
