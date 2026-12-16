---
name: aoxml-conversion
description: Convert Nadybot module replies from BBML strings (Text::makeBlob/makeChatcmd, <highlight>, <header2>, <tab>) to AoXML built with the AO\Markup\Build ("B::…") builders, and convert the module's test YAML to the format-aoxml style. Use this whenever a module's output code or its Tests/*.yaml is touched, whenever replies are added or reshaped, and when reviewing rendered markup, item links, windows/popups or B:: builders — even if the user doesn't say "AoXML".
---

# AoXML output conversion

Nadybot's reply output is being converted module by module from BBML strings
(`Text::makeBlob()`, `Text::makeChatcmd()`, `<highlight>…<end>`, `<tab>`, …) to AoXML
documents built with the builders of `AO\Markup\Build` (`use AO\Markup\Build as B;`).
The tree is the contract: strings are imported per target at the sink, content flows
unchanged, every exporter renders from it.

Read before converting: `vendor/nadybot/aomarkup/docs/Builder.md` (builder API),
`docs/AoXML.md` (the format), `docs/Nadybot.md`; living examples in
`vendor/nadybot/aomarkup/tests/Samples/`. Converted modules are the coding reference:
the canonical list is in `PROGRESS.md` next to this skill. `vendor/nadybot/aomarkup` is
read-only (see AGENTS.md): if the library lacks something, stop and describe the need
instead.

## Workflow

- The migration status lives in `PROGRESS.md` next to this skill: done, in progress and
  deferred modules (deferred always with reason and unblock condition), plus past
  decisions. Update it whenever a module is finished, a blocker arises, or a decision is
  made — not only at the end of a session.
- Grain: one line per module; per-file sub-checkboxes are allowed only while a module
  sits in "In progress" and are collapsed once it is done.

## Mapping old → AoXML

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

## Structure rules

- **Replies are blocks, line innards are inline.** Reply content is built from
  `B::p(...)`, `B::document(...)` and windows. Inside a line, compose with `B::text()`,
  `B::join(...)`, `B::br()`.
- `B::text()` is *inline*: adjacent inline runs in one flow merge into one paragraph.
  `B::p()` pins a paragraph boundary. For a standalone one-liner both render the same —
  but `B::p()` stays correct when someone later composes it into a bigger document.
- **Chat prefix rule:** the first rendered line of a message shares the line with the
  client's sender prefix. Never let a wide line (`<frame>` rules, 70-char dashes) be the
  first line of a message: announcements start with `B::br()` so the first line is empty,
  like the old leading `\n` did. Same for anything else the width of the chat prefix
  can break.
- Section titles: plain text title → `title` attribute; a title that needs a link or
  an item → `B::section(B::text(..., B::cmd(..., 'Sign up')), ...blocks)` — the
  positional first argument is the rich title. `title:` named form forces named args
  after it.
- Deep list sub-lines (`<tab><tab>` in the old blob) either stay at the parent's indent
  or get one `B::indent()` — decide per module like the wishlist ("lückenlos") did, and
  keep the choice consistent.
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
  `<strong>`. Item parameters are typed but stay `B::item(...)` (a link, not text). Without
  formatting where the old code had none (e.g. a winner name).
- **Channel notifications and broadcast announcements keep their old markup shape.**
  "{name} has started a raffle timer for …" is a notification, not a success — only
  "You have started a raffle timer …" would be. `<on>joined</on>` stays `B::on('joined')`.
- Old markup is preserved, new markup isn't invented: `<highlight>` → `B::strong`, a
  plain string stays plain unless it is a confirmation/refusal.

## Strings in replies

- `reply()` keeps accepting strings next to `Content`. Today a string is imported as BBML;
  one day strings will be read as AoXML instead (decided 2026-12-16).
- So a string in converted code must mean the same in both: plain text without BBML tags
  (`<highlight>`, `<end>`, `<tab>`, …). Anything with markup, or with `<`, `>` or `&` in
  the text, is built with the builders (`B::text()`, `B::p()`, …), never as a string.

## Persisted strings (DB)

- Strings users typed (wishlist items, search terms) may be plain text or pasted game
  markup (`<a href="itemref://…">…</a>`). Render them through a dual-parse helper like
  LOOT's `inlineDisplay()`: starts with `<item` → `Markup::inlineAoXml()`, starts with
  `<a ` → `Markup::inlineBbml()`, fallback `B::text(strip_tags($str))`. A raw string with
  tags inside a Content document would escape into dead links.
- Fields the *bot writes* (display columns) are written as AoXML now:
  `trim((new AoXmlSerializer())->export(B::document(B::item(...)), $this->markup->context()))`
  (LOOT's `displayFromIds()`). Old BBML rows still render through the dual parse.

## Widgets

- A widget is one class implementing `AO\Markup\Widget\Widget` with `#[AsWidget('name',
  void: false, block: true?, only?: [...])]`; constructor parameters are the attributes;
  `fallback(ExpansionContext $ctx, Node ...$children): Node` returns core nodes only.
  Native renderers per exporter are optional (`addNativeRenderer()`).
- **Registration is automatic**: `Markup::setup()` registers every declared class that
  implements `Widget` and carries `#[AsWidget]`. Core and modules (also foreign modules
  in `modules/`) only define the class — a name collision warns and the later class wins.
- Decoration has widgets of its own, so targets without colours (Discord) can drop
  it: rule lines around announcements are `<frame>` (`color` is a raw colour name,
  `#RRGGBB` or `rainbow`; `title` gives one `---[ TITLE ]---` line instead of two rules),
  text in changing colours is `<gradient style="rainbow">` or
  `<gradient from="#…" to="#…">` (`chunk` characters per colour; a style adds its emoji
  on both sides for targets that show emojis). Never build colour
  runs or dash lines by hand.
- Widget nodes can flow inline (`block: false`, like the `<frame>` widget: its fallback
  returns an inline `Fragment` of rule/line break/content lines) or stand as blocks
  (`block: true`). An inline fallback flattens without warnings; a nested `Paragraph`
  in inline position warns per render.
- **Library builder plumbing is `@internal` to AO.** Never call
  `ContentConverter`, `BuildContext` or `->node($context)` from Nadybot code. Convert
  content for a widget's children through the public API instead:
  `...B::p(...$content)->build()->children` (with an `assert($paragraph instanceof Paragraph)`).

## Tests

- Convert the module's YAML in the same round. Add `format: aoxml` at the file root to
  render `expect` assertions as AoXML (`<section title="…">`, `<strong>…</strong>`,
  `<item id="…" ql="…">`) instead of BBML (`<header2>`, `<highlight>`). Without the flag,
  everything renders as before.
- `expect-captured` stays route-rendered (AOML of the *message text*); for content
  replies the Send-events carry `Markup::bbml()` output, so captured text-fragment
  assertions usually keep matching through a string→content conversion. Run the module's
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
- **`B::section($title)` brings its own indent.** It is the `<header2>…<end>\n<tab>…`
  pair of the old blob: title line plus content indented once. An extra `B::indent()`
  inside it double-indents every line; it is only correct where the old content within
  the group was deeper (`<tab><tab>`). For line lists the mapping is `B::ul()`/`B::ol()`
  items — they render at the section's indent, no indent of their own needed.
- **`ListBuilder::addItem(...$pieces)` adds ONE item made of the pieces**, and adjacent
  inline pieces merge into one paragraph: `->addItem(...$rows)` collapses all rows into
  a single bullet on one line. Add one row per call (`->addItem($row)` in a loop) or
  `->add(B::li(...), …)`; spreading is only right when the pieces belong to one item.
- **`<ol>` over `<ul>` whenever the row order carries meaning** — a log of events in
  time (fights, kills, timers) is ordered, so its rows list in an `<ol>`.
- **One `<li>` is one row.** Never stack two rows inside one item with `B::br()` (or
  `B::join($rows, B::br())` as item content) to emulate the old blank lines between
  row groups — such content is layout by hand, reads as one broken line, and hides the
  row structure. Line breaks only go inside one logical row (a wrapped entry), and
  visibly separated rows are not Nadybot's job to lay out: if a list ever needs them,
  that is a feature of the list itself — one option on `<ol>`/`<ul>` that renders an
  empty line between items (e.g. `B::ul(separated: true)` → `<ul separated="true">`,
  AOML: empty line before every item but the first, default off) — and it would be a
  request to the library, not a `B::br()` stack in the module. Blank lines between row
  groups are simply lost with the list mapping. If the group itself is what the list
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
