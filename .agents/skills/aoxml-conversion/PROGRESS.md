# BBML → AoXML migration progress

_Last updated: 2026-12-06 (seeded — checkbox states beyond the reference modules are
unverified)_

**Stand:** 7 entries marked done (seeded from the docs); a code scan suggests 12 more
modules already import the builder — see "In progress". Scope: 53 module dirs in
`src/Modules/` + 18 sub-modules in `src/Core/Modules/` + shared Core code.

**Definition of done:** output code converted **and** the module's `Tests/*.yaml` carry
`format: aoxml` **and** the module's tests pass. A module stays "In progress" until all
three are true.

**How to update:**
- One line per module directory (and per Core area). Keep it to one line; add a short
  note only when it carries information (reference role, decided pattern, blocker).
- Per-file sub-checkboxes are allowed only under "In progress" — they are temporary.
  When the module is done, collapse them back to one line; anything left over moves to
  "Deferred" with its reason.
- "Deferred" entries always state why, and what would unblock them.
- Default conversion rules live in `SKILL.md` next to this file. Only new decisions or
  deviations from them are logged under "Decisions" (dated, newest first).

## Done

- [x] HELPBOT_MODULE — reference module per AGENTS.md
- [x] GSP_MODULE — reference module per AGENTS.md
- [x] Core: `!history` — reference per AGENTS.md
- [x] NEWS_MODULE — reference module per SKILL.md
- [x] LOOT_MODULE — reference for the dual-parse `inlineDisplay()` pattern
- [x] RAFFLE_MODULE — reference module per SKILL.md
- [x] FUN_MODULE — data (CSV/typed fun rows) stays BBML-by-sink; user-typed rows go
      through `FunController::inlineFunContent()` (dual parse); `death top` is a
      right-aligned number table now
- [x] DISC_MODULE — pasted disc via `PItem::itemLink()`, crystal link as `Disc::crystalLink()`
      (replaces the BBML `getCrystalLink()`); the choice window keeps the old `\n<pagebreak>`
      hints between rows as `B::pagebreak()` between `B::p()` choice lines

## In progress

_Per-file checkboxes only here — see "How to update". Both hints below should be removed
once the modules are classified._

_From a `use AO\Markup\Build as B;` code scan (2026-12-06), these modules already import
the builder, but imports alone don't prove conversion. Verify and re-classify:_

- [ ] `AI_MODULE`, `ALIEN_MODULE`, `BANK_MODULE`, `BASIC_CHAT_MODULE`,
      `GUILD_MODULE`, `ITEMS_MODULE`, `PACKAGE_MODULE`, `PRIVATE_CHANNEL_MODULE`,
      `PVP_MODULE`, `RAID_MODULE`, `WHOIS_MODULE` — from scan, extent unknown
- [ ] `PVP_MODULE` — scan shows the widest builder use (49 files: NotumWars/Attacks
      controllers, handlers, feed messages); likely furthest along, verify first

`Content`-only imports (DEV_MODULE, MASSMSG_MODULE, DISCORD_GATEWAY_MODULE, …) are
reply-infrastructure type hints, not conversion signals.

## Deferred

_Nothing known yet. Seed entries as: module — reason — what would unblock it._

## Decisions

_Log dated, newest first; only decisions not already covered by `SKILL.md`._

- 2026-12-06 — Follow-up review of the FUN_MODULE round fixed three structure bugs and
  tightened SKILL.md's pitfalls so they do not happen again: an extra `B::indent()`
  inside a section double-indents (the section indents its content itself), and
  `addItem(...$rows)` builds one item of many merging pieces (death message and
  greeting rows get one `addItem()` each inside their `B::ul()`). The fight round-up is a
  flat `<ol>`, one attack per item, numbered by order; the old empty lines between
  round pairs are lost with the list mapping on purpose — stacking item rows with
  `B::br()` to recreate them is forbidden (one `<li>` = one row); separated list rows,
  if ever needed, would be a feature of `<ol>`/`<ul>` itself and a library request.
- 2026-12-06 — FUN_MODULE finished. One-liners use `B::format()`/`formatError()`/`formatSuccess()`
  with `<strong>` slots, like RAFFLE does (verified). New decision: `<cmd>` links only click
  inside popups, so a command reference that was plain highlighted text in a windowless reply
  must not silently become a bare `B::cmd` there — after asking, FUN's `notRegisteredReply()`
  got the reply-side "[take part]" link to a window that carries `!death register` as a proper
  `<cmd>`; syntax references with placeholders stay strong text. Rule for the future: old markup
  was a link → map to `B::cmd` 1:1; old markup was plain text → ask before choosing plain vs
  popup-wrapped.
  `Text::alignNumber()` + `<tab>` number columns become a `B::table()` with the number cell
  `align: Align::Right` — the exporters' numeric cell padding keeps the old look, so `20<tab>Nady`
  reads the same (kept for future modules).
  Scope note: pre-existing bug left out of scope on purpose —
  `GreetController::sendRandomLogonGreeting()` sends the `getFunItem()` fallback
  "There is no item with that id." to org chat when no greeting matches; a separate
  bugfix round can guard the fun item lookup there.
- 2026-12-06 (seed): status seeded from AGENTS.md and SKILL.md; their reference lists
  disagreed (HELPBOT/`!history`/GSP vs NEWS/LOOT/RAFFLE) and were merged into "Done".
  Everything beyond the reference modules is unverified.
