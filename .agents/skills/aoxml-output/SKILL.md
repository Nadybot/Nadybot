---
name: aoxml-output
description: How Nadybot builds its output as AoXML with the AO\Markup\Build ("B::…") builders, how texts are stored, and how a module's test YAML checks the output with format-aoxml. Use this whenever a module's output code or its Tests/*.yaml is touched, whenever replies are added or reshaped, when reviewing rendered markup, item links, windows/popups or B:: builders, and when a module of someone else still builds BBML strings (Text::makeBlob/makeChatcmd, <highlight>, <header2>, <tab>) — even if the user doesn't say "AoXML".
---

# AoXML output

Everything Nadybot shows is an AoXML document, built with the builders of `AO\Markup\Build`
(`use AO\Markup\Build as B;`). The tree is the contract: content flows unchanged to the sink,
and every exporter renders from it.

## Documentation

- [AoXML, the format](https://github.com/Nadybot/AOMarkup/blob/main/docs/AoXML.md)
- [Builder, documents in code](https://github.com/Nadybot/AOMarkup/blob/main/docs/Builder.md)
- [How Nadybot uses the library](https://github.com/Nadybot/AOMarkup/blob/main/docs/Nadybot.md)
- [Examples](https://github.com/Nadybot/AOMarkup/tree/main/tests/Samples)

The same files are in `vendor/nadybot/aomarkup/`, in exactly the version the bot uses: if they
differ from GitHub, `vendor/` is right. It is read-only (see AGENTS.md): if the library lacks
something, stop and describe the need instead.

Good modules to learn from: NEWS_MODULE (stored texts), RAFFLE_MODULE (one-liners, widgets),
WHOIS_MODULE (field cards), ONLINE_MODULE (nested sections), RAID_MODULE (tables and lists).

## Structure rules

- **Replies are blocks, line innards are inline.** Reply content is built from
  `B::p(...)`, `B::document(...)` and windows. Inside a line, compose with `B::text()`,
  `B::join(...)`, `B::br()`.
- `B::text()` is *inline*: adjacent inline runs in one flow merge into one paragraph.
  `B::p()` pins a paragraph boundary. For a standalone one-liner both render the same —
  but `B::p()` stays correct when someone later composes it into a bigger document.
- **Chat prefix rule:** the first rendered line of a message shares the line with the
  client's sender prefix. Never let a wide line (`<frame>` rules, 70-char dashes) be the
  first line of a message: announcements start with `B::br()` so the first line is empty.
  Same for anything else the width of the chat prefix can break.
- Section titles: plain text title → `title` attribute; a title that needs a link or
  an item → `B::section(B::text(..., B::cmd(..., 'Sign up')), ...blocks)` — the
  positional first argument is the rich title. `title:` named form forces named args
  after it.
- Sub-rows that belong to one row are a nested `<ul>` inside that row's `<li>`
  (`B::li(B::p($line))->add($nestedList)`), not extra lines and not a `B::indent()`.
- `B::li()` only exists inside `B::ul()`/`B::ol()`. A paged log keeps its numbering across
  pages: `B::ol($offset + 1)`.
- Fields are a `<dl>`. A `<dd>` is already emphasised, so there is no `B::strong()` in it; an
  addition in brackets is its `unit`: `B::dd($rank, unit: "({$id})")`.
- Number columns are table cells with `B::td($n, align: Align::Right)`. Numbers inside a line
  or a note are padded with `B::number($n, width: 3)`.
- `B::join()` is for lists, its default separator is `', '`. Concatenate with `B::p(...)` or
  `B::text(...)`.
- Titles of windows and sections are attributes, so placeholders like `<myname/>` do not work
  in them: use `$this->config->main->character`.
- Commands of the game client (`/assist`, `/macro`, `/text`) are `B::client()`, never
  `B::cmd()`. `B::waypoint()` only takes whole coordinates.
- Paginating: don't split or truncate for `max_blob_size`. Give `<pagebreak/>` hints
  where a break is acceptable; the sink paginates. Sections are natural break points.

## One-liner semantics

- **`B::formatSuccess()` and `B::formatError()` are direct feedback to the acting user.**
  Confirmations ("You were removed from all raffle slots.", "The bank database has been
  updated.") and refusals ("There is already a raffle in progress.", "You are currently
  not in the raffle."). When the user's input was echoed inside (`<highlight>{search}<end>`
  in a "not found" reply), it becomes `<kbd>` (see below).
- Echoes in them: `<strong>{x}</strong>` for ids, numbers and values; `<kbd>{x}</kbd>`
  for what the *user typed*, echoed back **in the reply to that user**: their search term,
  name or free text in commands (e.g. a rejected duration argument, `!disc errornotfound`).
  `<kbd>` shows the round trip ("did you really mean this?"), not stored data: values read
  back from the DB follow the old markup (`<highlight>` → `<strong>`) even if a player once
  entered them, and window titles are plain-text attributes anyway, so "Items matching
  `<kbd>x</kbd>`" can only appear in the reply text, never in a title. This rule wins over
  keeping the old markup: a mistyped `<highlight>{search}<end>` becomes `<kbd>`, not
  `<strong>`. `<kbd>` brings its own quotes in plain text, so put none around it. Item
  parameters are typed but stay `B::item(...)` (a link, not text). Without formatting where the old code had none (e.g. a winner name).
- How both look is up to the settings `error_format` and `success_format`; never colour a
  message by hand to mark it as an error or a success. `UserException` is shown as an error.
- **Channel notifications and broadcast announcements are neither.**
  "{name} has started a raffle timer for …" is a notification, not a success — only
  "You have started a raffle timer …" would be. `<on>joined</on>` stays `B::on('joined')`.
- When converting, old markup is preserved, new markup isn't invented: `<highlight>` →
  `B::strong`, a plain string stays plain unless it is a confirmation/refusal.

## Strings in replies

- `reply()` keeps accepting strings next to `Content`. Today a string is imported as BBML;
  one day strings will be read as AoXML instead (decided 2026-12-16).
- So a string must mean the same in both: plain text without BBML tags
  (`<highlight>`, `<end>`, `<tab>`, …). Anything with markup, or with `<`, `>` or `&` in
  the text, is built with the builders (`B::text()`, `B::p()`, …), never as a string.

## Persisted strings (DB)

- What users typed is stored as AoXML with `StoredText::fromContent()` if it can have items,
  and rendered with `StoredText::display()`; anything else is stored as readable text. Which
  type a command's parameter needs for that is in the `command-parameters` skill.
- What the bot builds itself and stores (display columns) goes through
  `StoredText::fromContent()` as well, titles and labels show it with `StoredText::plain()`.
- Exports, sync events, and the relay protocols of other bots stay BBML: convert there with
  `StoredText::toBbml()` and `StoredText::fromBbml()`. There is no dual parse of stored texts;
  old rows are converted by a migration with `StoredText::migrateColumn()`.

## Texts that are not replies

- Messages of other bots are foreign AOML: `Markup::importExternal()`. Add our own parts with
  `B::prepend()` and `B::append()`, so only the foreign part is imported as such.
- Files of admins (rules, welcome message, custom commands) are read by `DocumentFiles`:
  `.aoxml` is AoXML, `.txt` is BBML.
- The `example` of a `#[NCA\NewsTile]`, template settings, the help in the docblocks of
  command handlers, and `README.aoxml` are AoXML. The descriptions of commands, settings and
  events are plain text.
- Commands are shown with the symbol of the channel they are sent to. Never write the symbol
  into a text: `B::cmd()` and `B::symbol()` know it.

## Widgets

When a reply needs something the core elements only imitate (a meaning of their own,
decoration, a look per target), build a widget: when and how is in the `aoxml-widgets`
skill. Existing ones: `<warning>`, `<frame>` (rule lines around announcements; `color` is a
raw colour name, `#RRGGBB` or `rainbow`; `title` gives one `---[ TITLE ]---` line),
`<gradient style="rainbow">` / `<gradient from="#…" to="#…">` for text in changing
colours. Never build colour runs or dash lines by hand.

## Tests

- Tests that check markup have `format: aoxml` at the root of the YAML file, which
  renders the output for `expect` as AoXML (`<section title="…">`, `<strong>…</strong>`,
  `<item id="…" ql="…">`) instead of BBML (`<header2>`, `<highlight>`).
- `expect-captured` stays route-rendered (AOML of the *message text*); for content
  replies the Send-events carry `Markup::bbml()` output. Run the module's
  tests exactly as the `module-tests` skill describes, then `composer test` (phpstan
  needs `-d memory_limit=2G`, psalm `--threads=1`).
- The full suite has no known failures: test runs load the PVP attack and victory history
  from fixed dummy data, so every failure is a real one.

## Pitfalls that cost time

- **Static style names always have `B::name()` shortcuts** — `strong`, `on`, `off`,
  `neutral`, `omni`, `clan`, `unknown`, `match`, `selected`, `syntax`, `kbd`, `error`,
  `success`, `u`, `i`, `black`, `white`, `yellow`, `blue`, `green`, `red`, `orange`,
  `grey`, `cyan`, `violet`. Write `B::off('cancelled')`, not `B::style('off',
  'cancelled')`. `B::style()` is for *dynamic* names only (e.g. `$faction->lower()`).
- Adding a class to a signature or docblock: check the use-group first. PHP resolves
  bare `Content`/`Document`/`InlineContent` into the module's own namespace silently.
- Imports that appear *only* in docblocks get removed by php-cs-fixer's
  `no_unused_imports` — reference them in code or use the FQCN in the docblock.
- `php-cs-fixer fix` regroups imports **after** your `php -l`: a duplicate `use`
  (same class in a group and standalone) becomes a compile fatal in the test run, not
  in the lint. Re-lint after every fixer pass.
- Positional arguments after named ones (`B::section(title: …, $block)`) throw at
  compile time; after argument unpacking (`...$arr`, `$one`) too — merge into an array
  and spread once.
- `B::cmd()`'s first parameter is mandatory: for an unavailable command use
  `command: null` with `unavailable: true`, not an empty string.
- **`B::section($title)` brings its own indent.** An extra `B::indent()` inside it
  double-indents every line. For line lists use `B::ul()`/`B::ol()` items — they render at
  the section's indent, no indent of their own needed.
- **`ListBuilder::addItem(...$pieces)` adds ONE item made of the pieces**, and adjacent
  inline pieces merge into one paragraph: `->addItem(...$rows)` collapses all rows into
  a single bullet on one line. Add one row per call (`->addItem($row)` in a loop) or
  `->add(B::li(...), …)`; spreading is only right when the pieces belong to one item.
- **`<ol>` over `<ul>` whenever the row order carries meaning** — a log of events in
  time (fights, kills, timers) is ordered, so its rows list in an `<ol>`.
- **One `<li>` is one row.** Never stack two rows inside one item with `B::br()` to get
  blank lines between groups of rows: that is layout by hand and hides the rows. If a list
  ever needs them, it is a request to the library. If the group itself is what the list
  counts, the group is the row: a fight round with its two attacks is one `<li>` with a
  `B::br()` between the attacks, so the `<ol>` numbers rounds (FUN_MODULE).
- **`<cmd>` links only click inside popups.** The game client delivers `chatcmd://`
  links in window content only; in the plain text of a message (a reply without a
  window) the link renders but does not click. That is why some old command references
  were plain highlighted text, e.g. "Use `!death register` to take part." in a tell
  line — do not turn such a reference into a bare `B::cmd()` there. **If the old markup
  was already a link, `Text::makeChatcmd` → `B::cmd` maps 1:1; if it was NOT a link,
  always ask the owner whether it should stay plain text or the reply should carry the
  command in a window** (`B::window('Death counter')->add(B::text('Use ',
  B::cmd('death register'), ' to take part.'))`, then `->link('[take part]')` as a
  format slot — windows of links in the reply are collected automatically).
- **Composing on one line: the *link*, not the *document*.** A `Document` (e.g. an
  `AltInfo::getAltsWindow()`) splices its body in as a **block** — ` :: ` before it
  ends the line and the popup drops to a paragraph of its own. For the old
  `"`$msg :: $blob"` same-line composition, take the inline piece instead
  (`AltInfo::getAltsLink()` returns the popup link) and pass it into
  `B::document(...)` after the `' :: '` separator; its window is carried along
  automatically. Same rule for other providers that expose both.
- Run `php -l` on every new file before the boot takes 2 minutes to fail on a parse
  error; module tests boot the whole bot (see `module-tests`).

## Old BBML → AoXML

For modules of others that still build BBML strings. The helpers of `Text` in the left column
no longer exist.

| Old BBML | AoXML | Why |
|---|---|---|
| `Text::makeBlob($title, $blob)` | `B::window($title)->add(...blocks)`, reply `$window->asDocument()` | The window is a top-level definition; popup links open it |
| a blob link inside a message | `$window->link($label)` inside `B::p(...)` | The link carries its window; no `asDocument()` needed in mixed messages |
| `Text::makeChatcmd($label, '/tell <myname> cmd')` | `B::cmd('cmd', $label)` | `$command` is mandatory and prefix/`<myname>`-free; `via:` chooses the channel |
| a command that cannot run now | `B::cmd(null, '[ON]', unavailable: true)` | Renders width-preserving like `<black>`, no link |
| `<highlight>…<end>` | `B::strong(...)` | The theme's highlight colour follows the style, not a tag name |
| `<on>` / `<off>` | `B::on(...)` / `B::off(...)` | enabled/disabled colour as semantic styles |
| raw colours `<yellow>` etc. | `B::yellow(...)` etc. | Raw colours exist for decoration like rule lines |
| `Util::date($t)` | `B::datetime($t)` | Content positions are semantic; keep `Util::date()` only in plain-text attributes (window titles, cmd labels) |
| `Util::date($t, false)` | `B::date($t)` | …same rule |
| `Util::unixtimeToReadable($sec)` | `B::duration($sec)` | `<duration>` falls back to the identical text ("6 days 3 hrs", "0 secs") |
| `Text::pluralize($n, 'x')` | `B::count($n, 'x')` | `"2 items"`, `"1 item"`; pass the irregular plural when needed |
| item link by row data | `B::item($low, $high, $ql, $name)` | The `<item>` element carries QL; the game renders the link |
| an item inside a command | `B::cmd(B::text('wish from ', B::item(…), ' from Bag'), 'ask')` | `<cmd>` content is text *and* `<item>`s; other markup degrades to its text |
| `<header2>…<end>` groups | `B::section($title)` per group | Title line + indent come with the section; blank lines between sections match old `\n\n` separations |
| `<tab>` prefix | the section's own indent, or `B::indent(...)` blocks | AoXML has no tab element |
| adjacent list rows | `B::indent(B::join($lines, B::br()))` or one `B::p(B::join($lines, B::br()))` | Blocks are auto-separated by an empty line (except Paragraph→Indent); joined lines stay adjacent |
| window title / cmd label with dates | keep `Util::date()` string | Attributes are plain text; no `<datetime>` elements inside them |
