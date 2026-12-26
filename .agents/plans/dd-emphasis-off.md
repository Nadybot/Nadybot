# `<dd emphasised="false">` — field values without the exporter's emphasis

Status: merged in the library, already in use — done 2026-12-25

`emphasised="false"` exists in AOMarkup (`DdlBuilder`/`DdBuilder`, all exporters render
unemphasised values) and `ClusterController` uses it for the `npreq` ranges
(`note="NP"`/`note="tradeskill for Jobe"`); the IMPLANT_MODULE tests passed with it
(68/68, 2026-12-25). The raw-colour workaround was never shipped. Lasting content lives
in the library's docs; this plan can be deleted.

## Goal

Field values (`<dd>`) are emphasised by every exporter: the game exporters wrap the whole
value in `<strong>`/`#FFFFFF` (`GameRenderer::value()`, vendor
`src/Export/Game/GameRenderer.php:282-291`), Discord wraps it in `**…**`
(`DiscordRenderer.php:487`). That is right for short values, but a mixed value stays
emphasised as a whole — there is no way to keep only part of it plain. The workaround
(wrap in `B::neutral()`/`B::white()` to trick the single-coloured-node heuristic) is
 dishonest: it forces an explicit colour onto the plain parts.

The NP-requirements list of `!npreq` (IMPLANT_MODULE, `ClusterController`) is the first
use case: values like `  10-  20 NP` where only the numbers should be strong.
The library's own field lists need the same escape hatch.

## Spec (what Nadybot expects from the library; names to be decided by the maintainer)

- `<dd emphasised="false">` (name TBD): the value's children are not emphasised by any
  exporter. Absent attribute (and `="true"`) keeps today's behaviour.
- Tree: `FieldValue` gets the flag (e.g. `bool $emphasised = true`).
- Builder: `DdBuilder` gets an `emphasised:` constructor parameter (like `unit:`,
  `note:`) — `B::dd($numbers, ' ', $label, emphasised: false)`; per-value, not
  per-field, but `DlBuilder::addField()` should also be able to pass it through
  (e.g. `emphasised: false` argument).
- `B::dd()` with emphasised=false takes plain blocks/inline content exactly like today
  (multiple arguments are one value, as in `B::text()` usage).
- Affected exporters:
  - AOML/game (`GameRenderer::value()`): no `<strong>` wrap, children rendered as-is.
  - BBML export: the named styles inside are kept (numbers stay `<strong>` when the
    content says so), no extra wrap around the value.
  - HTML: no `<strong>`/bold wrapper on such a value.
  - Discord: no `**…**` wrapper.
  - Monospace/ANSI/plain text: no emphasis there today, no change; numeric alignment
    of values must ignore the flag (it measures children only).
  - `unit` and `note` are unaffected by the flag.
- Parser: `emphasised="false"` on `<dd>` sets the flag; unknown values (`="x"`) behave
  like unknown boolean attributes anywhere else (canonical `border="true"` convention).
- Serializer emits the canonical `emphasised="false"` only when set.
- Docs: `docs/AoXML.md` (the `<dl>`/field section) and `docs/Builder.md`; a sample in
  `tests/Samples/` — `expected.*` first, then the code (the repo's stated process).

## Nadybot usage

```php
// B: NP-requirements for a QL: only the numbers emphasised, not the label
foreach (ClusterGrade::cases() as $grade) {
    $range = $ranges[$grade->value];
    $list->addField(
        B::cmd("npreq {$grade->value} {$ql}" . ($jobe ? ' jobe' : ''), ucfirst($grade->value)),
        B::dd(
            B::strong(B::number($range->min, width: 4)),
            '-',
            B::strong(B::number($range->max, width: 4)),
            ' ',
            $jobe ? 'tradeskill for Jobe' : 'NP',
            emphasised: false,
        ),
    );
}
```

Expected game output for one line (dd-first list, 4-wide right-aligned numbers):

    1  10-  20 NP        (today: numbers AND label in #FFFFFF; only the numbers should be)

Expected Discord: `**  10-  20** NP`. No raw-colour workaround, no `<neutral>` wrapper
at the call site.

## Open questions

- Attribute and flag names on AoXML side (`emphasised`? the maintainer decides).
- API on the builder side: constructor parameter vs `->emphasised(false)` method.
- Should the flag also exist as `<dl emphasised="false">` default for the whole list?

## Steps

- [ ] 1. Prompt handed to the AOMarkup instance, feature merged there (expected.* first)
- [ ] 2. `composer update` (replaces the symlink — ask first, per AGENTS.md)
- [ ] 3. Nadybot: switch `!npreq` (and any other raw-colour workaround call site) to
      `emphasised: false`; Nadybot-side expectations: its own unit tests +
      IMPLANT_MODULE bot tests
