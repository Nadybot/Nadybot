---
name: aoxml-widgets
description: When and how to build an AoXML widget in Nadybot (a class with #[AsWidget], like <warning>, <frame>, <gradient> or the recipes' <step-repeat>) instead of composing core elements. Use whenever output needs something the core elements of AoXML only imitate (a meaning of its own, decoration, a block that should look different per target), when a reply builds the same composite of paragraphs, quotes, colours or rule lines in several places, and before writing or changing any class that implements AO\Markup\Widget\Widget or a native renderer.
---

# AoXML widgets

A widget is an element of our own in the document tree: `<warning>`, `<frame>`,
`<gradient>`, `<step-repeat>`. It names *what* something is; its fallback says how it looks
everywhere, and a native renderer can make one target show it its own way.

## When to build one

Build a widget when **the core elements would only imitate the meaning**:

- **The thing has a meaning of its own** that no core element has. A repeated recipe step
  is not a quote, even if it looks like one: `<step-repeat times="4" item="…">` keeps the
  meaning, `<quote>` around a section loses it. Tests then check the meaning
  (`<step-repeat times="4"`), not the look.
- **It is decoration**: rule lines, colour runs, signs. Targets without colours (Discord,
  plain text) must be able to drop or replace it, which they only can if they know it is
  decoration (`<frame>`, `<gradient>`, the sign of `<warning>`). Never build dash lines or
  colour runs by hand.
- **Targets should show it differently**: a dropdown in Discord and the web UI, links in
  the game (`<choice>`), an embed field in Discord (`<frame>`). Even if every target uses
  the fallback today, the widget is where a native renderer can go later.
- **The same composite appears in several places** (a paragraph with a fixed text plus a
  quote, a coloured sign plus text): one widget instead of copies that drift apart.

Do **not** build one when:

- A core element already says it: `<strong>`, `<section>`, `<dl>`, `<quote>` for a real
  quote, `<warning>` for a warning, `<kbd>` for typed input, `<cmd>`, `<item>`.
- It is layout for a single reply that carries no meaning (spacing, the order of blocks).
- It is not specific to Nadybot: an element every bot could use belongs in AOMarkup.
  `vendor/` is read-only; describe the need to the aomarkup project instead (what is
  missing, how Nadybot would use it, the expected output), as AGENTS.md says.

**Names and attributes are API design**, which the maintainer decides: propose the element
with its name, attributes and an AoXML example, with a recommendation, and wait for the answer
before building it. Check that the name is free: AOMarkup already has `repeat`, `keep`,
`choice`, `option`, `slider`, `param`, `datetime`, `date`, `time`, `duration`,
`unavailable` (see `vendor/nadybot/aomarkup/docs/AoXML.md`).

## Where it goes

- Used by the core or by several modules: `src/Core/Markup/Widgets/`
  (`Nadybot\Core\Markup\Widgets`).
- Used by one module only: in that module, next to what renders it, e.g.
  `src/Modules/RECIPE_MODULE/Display/StepRepeat.php`.

Registration is automatic: `Markup::setup()` registers every declared class that
implements `Widget` and carries `#[AsWidget]`; module directories are loaded recursively,
so any file in the module works. A name collision warns and the later class wins.

## How to build one

```php
use AO\Markup\{Build as B, Content};
use AO\Markup\Builder\WidgetBuilder;
use AO\Markup\Node\{Keep, Node, Paragraph, Quote, Style, StyleName, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget};

/** What it is, with an AoXML example and how the fallback looks */
#[AsWidget('step-repeat', void: false, block: true)]
final class StepRepeat implements Widget {
	public function __construct(
		public readonly int $times,
		public readonly string $item,
	) {
	}

	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		return new Keep(
			new Paragraph(new Text('Do this '), new Style(StyleName::Strong, new Text("{$this->times} times")), new Text(", each time with a new {$this->item}:")),
			new Quote(...$children),
		);
	}

	public static function of(int $times, string $item, Content ...$content): WidgetBuilder {
		return B::widget(new StepRepeat($times, $item), ...$content);
	}
}
```

- **Constructor parameters are the attributes.** The registry hydrates them from AoXML by
  name and type (int, float, bool, string, backed enums, defaults). Attributes are plain
  text: a name goes in as a string, never as markup or a link.
- **`#[AsWidget]`**: `void: false` if it has content; `block: true` if it stands on its
  own like a paragraph, `false` if it flows in a line; `only: [...]` limits the child
  elements (like `<choice>` allows only `<option>`).
- **`fallback()` returns core nodes only** (`AO\Markup\Node\…`) and nothing bot-specific:
  no settings, no database, only its attributes, its children and `$ctx` (the target's
  text metric). A block widget returns **one** block node: wrap several blocks in a `Keep`
  (also keeps them on one page) or another block container. An inline widget returns a
  `Fragment` or a `Style`; a `Paragraph` in inline position warns on every render.
- **A static `of()`** that returns `B::widget(new Widget(...), ...$children)` is how
  Nadybot code builds it; callers never construct nodes.
- **Library builder plumbing is `@internal` to AO.** Never call `ContentConverter`,
  `BuildContext` or `->node($context)`. To turn content into nodes for the fallback, go
  through the public API: `...B::p(...$content)->build()->children`.
- **Native renderers** are optional: a class implementing `AO\Markup\Export\NativeRenderer`
  with `#[AsNativeRenderer(NativeRendererFormat::…)]`, no required constructor parameters,
  no per-message state (one instance for all messages), registered automatically like
  widgets. Example: `src/Core/Markup/Widgets/FrameDiscordRenderer.php`.

## Tests and docs

- **Unit tests** of the fallback per target that matters (`PlainExporter`,
  `AomlExporter`, `BbmlExporter`, `AnsiExporter`), and that `AoXmlSerializer` writes the
  element with its attributes. For a round trip, parse with a registry that knows it:
  `$registry = WidgetRegistry::withBuiltins(); $registry->register(MyWidget::class);`.
  Examples: `tests/Core/Markup/Widgets/WarningTest.php`,
  `tests/Modules/RECIPE_MODULE/StepRepeatTest.php`.
- **Module tests** with `format: aoxml` see the element itself
  (`<step-repeat times="4" item="Bracelet Circuitry">`): assert the meaning there, the look
  belongs to the unit tests.
- **Spec**: the module's spec names the element, its attributes and its fallback, so the
  look is decided once (e.g. F2 in `RECIPE_MODULE/docs/RecipeDisplay.md`). A widget of the
  core is described in its class docblock.
