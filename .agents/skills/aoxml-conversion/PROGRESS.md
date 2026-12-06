# BBML → AoXML migration progress

_Last updated: 2026-12-06 (seeded — checkbox states beyond the reference modules are
unverified)_

**Stand:** 6 entries marked done (seeded from the docs); a code scan suggests 12 more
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

## In progress

_Per-file checkboxes only here — see "How to update". Both hints below should be removed
once the modules are classified._

From a `use AO\Markup\Build as B;` code scan (2026-12-06), these modules already import
the builder, but imports alone don't prove conversion. Verify and re-classify:

- [ ] `AI_MODULE`, `ALIEN_MODULE`, `BANK_MODULE`, `BASIC_CHAT_MODULE`, `FUN_MODULE`,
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

- 2026-12-06 (seed): status seeded from AGENTS.md and SKILL.md; their reference lists
  disagreed (HELPBOT/`!history`/GSP vs NEWS/LOOT/RAFFLE) and were merged into "Done".
  Everything beyond the reference modules is unverified.
