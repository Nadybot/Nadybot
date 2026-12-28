# Footer look: always italic where the target has italics

Status: blocked (waits on the AOMarkup maintainer's decision; the request below goes to
the library repo's own Claude instance)

## Goal

Nadybot uses `<footer>` for closing notes (ALIEN's credits, CORE's "See … for an
explanation of the command syntax", GUIDE's "Powered by", the guide files' own footers).
The old BBML output of the AOU guide had them in `<i>Powered by …</i>`; the conversion
dropped that as "look in the content". The owner now wants the italics where the look was:
decided once in the library, like the field value's `<note>` got it — not re-decided by
every module.

## The ask (to the AOMarkup maintainer)

`<footer>` gets a look per target, the way the `<note>` of a `<dd>` has one (docs/AoXML.md
§2.1: "always in italics and never emphasised"):

| Target | Footer look |
|---|---|
| AOML / BBML (game) | every rendered line of the footer's content as `<i>…</i>` |
| ANSI | in italics (`ESC[3m`/`ESC[23m`) |
| Plain text | no change (no italic font, like the note) |
| HTML | `<footer class="aom-footer"><i>…</i></footer>` — the semantic element keeps its class, the `<i>` carries the look |
| Discord | open question (see below) |

Rationale, per the spec workflow (spec first, then the code):
- `docs/AoXML.md` §2, the `<footer>` row: add the look sentence, the same way the
  `<dd>`/`<note>` paragraph states its per-target look.
- `src/Node/Footer.php` docblock: the same sentence.
- Renderers: `GameRenderer` ($node instanceof Footer, line ~149 — currently
  `$this->blocks($node->children)`), `MonospaceRenderer` (~line 176, shares a case with
  Center/Right), `HtmlRenderer` (line ~137).
- Line-wise wrap is required: a `Footer` may have block children (the CoverageTest example
  is `Footer(new Paragraph(...))`); a single `Style(StyleName::Italic, ...)` around all
  children puts a Paragraph inside an inline node and the exporters warn. Wrapping every
  *rendered line* (empty separator lines stay empty) behaves in both shapes.
- Ripple: the five samples with footers — `02-history`, `03-aggdef` (two lines),
  `04-items`, `07-history-pages`, `09-event-calendar` — change their `expected.aoml`,
  `expected.bbml`, `expected.ansi` (notation `{i}`/`{/i}`) and `expected.html`. `expected.txt`
  is unchanged. The ANSI notation files are stateful (`{/}` = back to the previous colour),
  so they are edited by hand from the exporter's output, not regenerated.

## Nadybot side after the merge + `composer update`
- `HELPBOT_MODULE/ArbiterController` wraps `B::footer(B::i(...))` — the inner `B::i` goes
  away (would be double-italic), its module tests re-run.
- `tests/Core/Markup/SettingThemeTest::knowsEveryStyle` unaffected: no new `StyleName`.

## Open questions
- **Discord**: the owner named game, plain/ANSI and HTML, not Discord. Today the footer is
  the embed's footer text there (its own small/grey look). Leave it, or also wrap in
  `*…*`/italic in the non-embed path? *Owner decides.*
- Look via `<i>` in the content instead (Nadybot's own choice, no library change) is the
  fallback if the maintainer prefers the footer to stay a pure slot.

## Steps
- [x] 1. Analysis of where the look would land (renderer files, doc, samples ripple)
- [x] 2. The owner confirms the ask (2026-12-28: "immer kursiv im Spiel und Plain/ANSI und HTML, korrekt?")
- [ ] 3. Hand the prepared prompt to the AOMarkup repo's Claude instance
- [ ] 4. Merge + push, then `composer update nadybot/aomarkup` in Nadybot (owner runs it)
- [ ] 5. Drop the double-italic in `ArbiterController`, re-run HELPBOT_MODULE tests,
      then `composer test`
