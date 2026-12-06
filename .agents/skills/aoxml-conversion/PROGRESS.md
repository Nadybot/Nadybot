# BBML → AoXML migration progress

_Last updated: 2026-12-06 (WHOIS_MODULE finished — code + `format: aoxml` tests,
15/15 module tests and `composer test` pass)_

**Stand:** 11 entries marked done (reference modules per AGENTS/SKILL.md verified; FUN,
DISC, ITEMS, WHOIS converted in rounds). The "In progress" extents are grep-scan facts
(BBML-marker files per module), not yet test-verified except where noted.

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
- [x] ITEMS_MODULE — code converted in earlier commits (`da9e20289`, `80cb29da3`,
      `cf3750876`), this round verified it against SKILL.md (kbd/strong slots, dl, right-aligned
      tables) and switched Tests to `format: aoxml`; user search stays verbatim in window/section
      titles (old `<header2>` content had it raw too — parity), boss immortal expectations now
      match the `<dt>…</dt><dd>…</dd>` serialization. Legacy `AODBEntry::getLink()/getIcon()`
      stay: shared helpers for the not-yet-converted BANK/LOOT/RECIPE/etc.
- [x] ALIEN_MODULE — code was already fully converted, this round finished it with the test
      migration: `Tests/alien.yaml` now `format: aoxml` (`<section title>` for the leprocs
      choice list, `<item id="…" ql="…">` instead of the `itemref://` expect); 74/74 tests pass.
- [x] WHOIS_MODULE — the field card is a `<dl>` now (see decision), the info-line popups
      compose via `B::document(...$pieces)` with the alts popup from `AltInfo::getAltsLink()`;
      `getInfo()`/`getAltsWindow()` already returned AoXML, the old `markup->bbml()` calls
      dropped; first module to use `B::kbd()` for user-typed echoes; tests `format: aoxml`,
      15/15 pass (the fresh-DB-broken `findplayer e` expect adapted — see decision).

## In progress

_Extents from the 2026-12-06 scan (files whose output still emits BBML markers)._

- [ ] `PVP_MODULE` — furthest along of the partial ones: 7 files on `B::`, 6 still
      emitting BBML (GasInfo, TrackerArgumentParser, LandController, SiteTrackerController,
      AttacksController, NotumWarsController)
- [ ] `AI_MODULE` — 4 BBML files, no builder imports yet
- [ ] `BANK_MODULE` — 2 BBML files, 1 on the builder
- [ ] `BASIC_CHAT_MODULE` — 6 BBML files
- [ ] `GUILD_MODULE` — 4 BBML files
- [ ] `PACKAGE_MODULE` — 1 BBML file, 1 on the builder; smallest full conversion
- [ ] `PRIVATE_CHANNEL_MODULE` — 3 BBML files, 1 on the builder
- [ ] `RAID_MODULE` — 7 BBML files, 1 on the builder; largest in file count (68)

`Content`-only imports (DEV_MODULE, MASSMSG_MODULE, DISCORD_GATEWAY_MODULE, …) are
reply-infrastructure type hints, not conversion signals.

## Deferred

_Nothing known yet. Seed entries as: module — reason — what would unblock it._

## Decisions

_Log dated, newest first; only decisions not already covered by `SKILL.md`._

- 2026-12-06 (WHOIS) — The `Field: <highlight>value<end>` info card of the whois reply is
  `<dl>` now (`<dt>Field</dt><dd>value</dd>`). This accepts the exporters' field-name
  padding (AOML renders aligned `Field: value` columns), deviating visibly from the old
  unpadded lines on purpose — same field-list design the banlist sample and the ITEMS
  round already ship. `Name History` stays a plain `<section>` (no dl): its rows are
  date lines, not fields.
- 2026-12-06 (WHOIS) — First use of `B::kbd()`: "Could not find any players matching",
  "No history available for character (id)", "Character … does not exist" echo the user's
  typed search/name/id in `<kbd>` inside `B::formatError()`; stored data echoes stay
  `<strong>`. "The user ID … does not exist." had no old markup and stays plain inside
  the error.
- 2026-12-06 (WHOIS) — The tests' `findplayer e` assumed a player with "e" in the name
  in the players table of a fresh database — nothing in the run stores one (only Nady,
  Nadybot, Pigtail land there via the whois/self lookups), so this expect could never
  match on a fresh DB. Latent bug of the old suite, not caused by the conversion; test
  adapted to `findplayer nady` (requires `whois-nady5`), intent kept (substring search).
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
