# Recipe display

How the bot shows a recipe: the rules `!recipe` follows when it renders recipes, and
`!filigree` for the Filigree Rings (section 6). Every player can tailor parts of the
display with `!recipecfg` (section 7). The data
the rules work on is described in the recipe format
([RecipeFormat.md](https://github.com/Nadybot/Recipes/blob/main/docs/RecipeFormat.md) of Nadybot/Recipes) and how the bot gets it in
[RecipeData.md](RecipeData.md).

The document goes from the coarse to the fine: the window, then the blocks in it, then
the formats the content of the blocks is written in.

## How to read this

- Every rule is one fact with an ID of its own (`B2.3`), so a test can check exactly one
  rule and name it (`b2Dot3AStepWithAlternativesGetsOneLine`).
- **MUST** and **MUST NOT** mark what the output has to do. Text without them explains.
- A format has a name in capitals and an ID: INGREDIENT (F6). A rule that says "in the
  format INGREDIENT" means: the content MUST follow every rule of F6.
- A rule only refers to formats further down, never back up.
- Rules are stated for the AoXML document a command builds, not for what an exporter
  makes of it. Examples are AoXML snippets; `…` stands for content that other rules
  describe.

## Terms

| Term | Meaning |
|---|---|
| recipe | A recipe file with `steps`, see the recipe format |
| meta recipe | A recipe file without `steps` that lists other recipes |
| step, way | As in the recipe format: a step has one or more ways that make the same results |
| use | The source or the target of a way: an item of the recipe, with the QL limits it may have |
| side | Source or target |
| given QL | The QL of the result the user asked for: `!recipe 1484 255`, or a search with a QL (S7) with one hit; without one, the QL of the final results if they all have the same single QL (`ql`, or `minQl` equal to `maxQl`) |
| known QL | With a given QL, the QL an item or a side needs, computed back from the result (see RecipeData.md, "In the bot"); with or without a given QL, the `ql` of an item with a fixed QL |
| final result | An item that is a result of a step and no use of a later step |
| QL range | The QLs an item may have in the recipe: its `ql`, or `minQl` to `maxQl` |
| id-pair | One row of the item database: a lowId, a highId and the QL range between them |
| family | The id-pairs that are the same item in different QL ranges, see `ItemFamily`; a family is a group of `item_groups` and may have a name in `item_group_names` |
| top QL | The highest QL an item exists in, over its whole family |

## Preferences

The display depends on these preferences (see `Preferences`). A rule that starts with
"With `{preference}` `{value}`" only applies then. The rules without a condition, and the
examples, describe the display with the defaults, but with `recipe-steps` `text-only`.

| Preference | Values | Default | Applies to |
|---|---|---|---|
| `recipe-layout` | `horizontal`, `vertical` | `horizontal` | the ways of a step |
| `recipe-steps` | `text-only`, `icon-left`, `icon-above`, `icon-only` | `icon-above` | the items in the Steps |
| `recipe-ingredients` | as `recipe-steps` | `text-only` | the items in the Ingredients and in You also need |
| `recipe-limits` | `show`, `hide` | `show` | the rules of relative limits |
| `recipe-skills` | `detailed`, `one-line` | `detailed` | the skills of a way |
| `recipe-consumed-style` | `none`, `suffix-text`, `parentheses`, `prefix-symbol`, `suffix-symbol` | `none` | the mark of an ingredient that is used up |
| `recipe-not-consumed-style` | as `recipe-consumed-style` | `suffix-text` | the mark of an ingredient that is not used up |
| `recipe-search-results` | `hide`, `show` | `hide` | a link to the result of each hit of a search |

- **P1** The display MUST follow the preferences of the character who called the command,
  in every channel. A preference the player has not set MUST have the value of the
  setting of the same name in snake_case (`recipe_layout`), the bot's default.
- **P2** The preferences MUST apply to `!recipe`, `!discrecipe`, the ways of
  `!filigree` and the recipes of `!arulsaba`; `recipe-search-results` to the hits of
  `!recipe {search}` (S6).

## 1 Window

- **W1** Without a given QL, and if the final results have one single QL, the title of
  the window MUST be `Recipe for {name}`, with `{name}` the `name` of the recipe.
- **W2** Otherwise, with a given QL, the title MUST be `Recipe for {name} (QL {ql})`.
- **W3** The window MUST hold these blocks in this order:
  1. the Header (B1),
  2. the Ingredients (B2),
  3. You also need (B3), if and only if the recipe needs an object or an NPC,
  4. one Step (B4) per step of the recipe, in the order of the recipe,
  5. the Notes (B5), if and only if the recipe has `notes`.
- **W4** A `<pagebreak/>` MUST come right before every Step and right before the Notes,
  and nowhere else.
- **W5** If the given QL is outside the QL range of a final result, there MUST NOT be a
  window. The reply MUST be the final result linked (F21) in the lowest QL of its range,
  followed by ` only exists in QL {range}.`, with `{range}` `{ql}` for a fixed QL, else
  `{min}-{max}`.

- **W6** The window MUST end with
  `<footer>Use <cmd>recipecfg</cmd> to tailor the display of recipes to your needs.</footer>`.

```xml
<p><item id="116804" ql="179">Nano Crystal (A Maker's Touch)</item> only exists in QL 179.</p>
```

```xml
<window title="Recipe for Rebellion Rifle (QL 255)">
	<dl>…</dl>
	<section title="Ingredients">…</section>
	<section title="You also need">…</section>
	<pagebreak/>
	<section title="Step 1">…</section>
	<pagebreak/>
	<section title="Step 2">…</section>
	<pagebreak/>
	<section title="Notes">…</section>
	<footer>Use <cmd>recipecfg</cmd> to tailor the display of recipes to your needs.</footer>
</window>
```

## 2 Blocks

### B1 – Header

- **B1.1** The Header MUST be a `<dl>`.
- **B1.2** Its first field MUST be `Recipe Id` with the ID of the recipe.
- **B1.3** Its second field MUST be `Author` with the `author` of the recipe, or
  `Unknown` if it has none.
- **B1.4** If the recipe is part of a meta recipe, its third field MUST be `Part of`
  with a `<cmd>` to `recipe {id}` of the meta recipe, labelled with its name.
- **B1.5** If the recipe is part of no meta recipe, there MUST NOT be a `Part of` field.
- **B1.6** A recipe that a command builds from a template recipe (`!discrecipe`, from
  recipe 45, or recipe 1702 for a disc of the alternative process) has no ID of its own: its window MUST NOT have a Header.

```xml
<dl>
	<dt>Recipe Id</dt><dd>1484</dd>
	<dt>Author</dt><dd>Nadyita</dd>
	<dt>Part of</dt><dd><cmd label="Rifles">recipe 62</cmd></dd>
</dl>
```

### B2 – Ingredients

- **B2.1** The Ingredients MUST be a `<section title="Ingredients">` holding one `<ul>`.
- **B2.2** The list MUST start with one `<li>` per item every way needs, in the format
  INGREDIENT (F6), in the order the items are first used.
- **B2.3** After them, if the recipe has at least one step with more than 1 way, the list MUST have one `<li>` per step whose ways need different
  items, in the format ALTERNATIVES (F5), in the order of the steps.

```xml
<section title="Ingredients">
	<ul>
		<li>…</li>                  <!-- INGREDIENT -->
		<li>…</li>                  <!-- INGREDIENT -->
		<li>…</li>                  <!-- ALTERNATIVES -->
	</ul>
</section>
```

### B3 – You also need

- **B3.1** You also need MUST be a `<section title="You also need">` holding one `<ul>`.
- **B3.2** The list MUST have one `<li>` per object or NPC every way needs, in the
  format WORLD-ITEM (F7).

### B4 – Step

- **B4.1** The nth Step MUST be a `<section title="Step {n}">`, counting from 1.
- **B4.2** A step done more than once MUST be in the format REPEAT (F2) around its
  section.
- **B4.3** With a given QL, the warnings of the step MUST follow, each a paragraph in the
  format WARNING (F3).
- **B4.4** Then MUST come the ways of the step, each in the format WAY (F1), in the
  order of the recipe.
- **B4.5** Between two ways there MUST be a paragraph `<strong>OR</strong>`.
- **B4.6** If the step has `notes`, they MUST come last, as the AoXML they are.

```xml
<section title="Step 2">
	<p>…</p>                        <!-- WARNING -->
	<p>…</p>                        <!-- WAY -->
	<p><strong>OR</strong></p>
	<p>…</p>                        <!-- WAY -->
	<p>Notes of the step</p>
</section>
```

### B5 – Notes

- **B5.1** The Notes MUST be a `<section title="Notes">` holding the `notes` of the
  recipe, as the AoXML they are.

## 3 Formats

### Block formats

#### F1 – WAY

- **F1.1** A WAY MUST start with one paragraph whose lines are separated by `<br/>`.
- **F1.2** Its first line MUST be in the format COMBINE (F4).
- **F1.3** For each side whose limits stay relative (F16.6), or whose limits are computed
  from a side whose QL is only the lowest that is enough or from a QL range (F16.7), a
  line in the format LIMIT-LINE (F8) MUST follow, with the rule as text: the source first,
  then the target.
- **F1.4** Then MUST follow the skills of the way in the format SKILLS (F9), if F9 gives
  any.
- **F1.5** If the way has `notes`, they MUST come last, as the AoXML they are.
- **F1.6** With `recipe-limits` `hide`, a WAY MUST NOT have LIMIT-LINEs (F1.3).
- **F1.7** With `recipe-layout` `vertical`, a WAY MUST NOT have LIMIT-LINEs either: the
  limits follow the uses in COMBINE (F4.10).
- **F1.8** With `recipe-steps` `icon-above` and `recipe-layout` `horizontal`, COMBINE is
  a table (F4.13): the WAY MUST start with that table, and the paragraph of F1.1 MUST
  follow it with the other lines, if there are any.

```xml
<p>
	…<br/>                          <!-- COMBINE -->
	…<br/>                          <!-- LIMIT-LINE -->
	Skills:                         <!-- SKILLS -->
</p>
<indent><dl colon="false">…</dl></indent>         <!-- SKILLS -->
<p>Notes of the way</p>
```

#### F2 – REPEAT

- **F2.1** A REPEAT MUST be a `<step-repeat times="{n}" item="{name}">` around the step,
  `{n}` being its `times` and `{name}` the name of the item it `repeats`, as plain text:
  the name of its family if it has one, else its name in the item database, else
  `Item {lowId}`; several ways that repeat different items join their names with ` or `.
- **F2.2** `<step-repeat>` is a widget of the module (`Display\StepRepeat`). Its fallback
  MUST be the paragraph `Do this <strong>{n} times</strong>, each time with a new {name}:`
  and the step in a `<quote>`, both in a `<keep>`.

```xml
<step-repeat times="4" item="Bracelet Circuitry">
	<section title="Step 3">…</section>
</step-repeat>
```

#### F3 – WARNING

- **F3.1** A WARNING MUST be a `<warning>`.
- **F3.2** The first warning of a step MUST be
  `Cannot compute the required QLs of this step due to missing dependencies.` if a QL of
  the step cannot be computed.
- **F3.3** Then MUST follow one warning per item the step needs in a QL the item does not
  exist in: the item linked (F21) in the lowest QL of its QL range, without a QL after it,
  then ` is needed in QL {ql}, but only exists in QL {lowest}-{highest}.`

```xml
<warning><item …/> is needed in QL 260, but only exists in QL 1-200.</warning>
```

### Line formats

#### F4 – COMBINE

- **F4.1** The COMBINE of a way with a target MUST be the source in the format USE
  (F10), `<strong> + </strong>`, the target in the format USE (F10),
  `<strong> = </strong>`, then the results.
- **F4.2** The COMBINE of a way without a target MUST be `Use (right-click) `, the
  source in the format USE (F10), `<strong> = </strong>`, then the results.
- **F4.3** Each result MUST be in the format RESULT (F11), and several results MUST be
  joined with `<strong> + </strong>`.
- **F4.4** A result that is a NODROP item, in a way whose source and target (if any) are
  both not NODROP, MUST be followed by ` <red>NODROP</red>`.
- **F4.5** A result that is not a NODROP item, in a way whose target is NODROP, MUST be
  followed by ` <green>YESDROP</green>`.
- **F4.6** The NODROP flag of an item MUST be the one of the id-pair it is linked with
  (F21); a result that is a text MUST NOT be followed by either.

```xml
<item …/> @ QL 125+<strong> + </strong><item …/><strong> = </strong><item …/>
Use (right-click) <item …/><strong> = </strong><item …/>
<item …/><strong> + </strong><item …/><strong> = </strong><item …/> <red>NODROP</red>
<item …/><strong> + </strong><item …/><strong> = </strong><item …/> @ QL 200 <green>YESDROP</green>
```

- **F4.7** With `recipe-layout` `vertical`, COMBINE MUST have one line per use and per
  result instead, joined with `<br/>`: the source, a line `<strong>+</strong>`, the
  target, a line `<strong>=</strong>`, then the results.
- **F4.8** With `recipe-layout` `vertical`, several results MUST each be on a line of
  their own, with a line `<strong>+</strong>` between two of them.
- **F4.9** With `recipe-layout` `vertical`, the line of the source of a way without a
  target MUST start with `Use (right-click) `, and the line `<strong>=</strong>` MUST
  follow it.
- **F4.10** With `recipe-layout` `vertical`, a use whose side would have a LIMIT-LINE
  (F1.3) MUST be followed on its line by ` <i>(QL {limits})</i>`, with `{limits}` as in
  F8.1, unless `recipe-limits` is `hide`.
- **F4.11** With `recipe-layout` `vertical`, NODROP and YESDROP (F4.4, F4.5) MUST follow
  the line of their result.
- **F4.12** With `recipe-layout` `vertical` and `recipe-skills` `one-line`, the last
  line of the results MUST be followed by ` - ` and the skills in the format SKILLS
  (F9.6).

```xml
<item …>Robot Junk</item> @ QL 107+ <i>(QL at least 53% of the QL of the target)</i><br/>
<strong>+</strong><br/>
<item …>Screwdriver</item> @ QL 10<br/>
<strong>=</strong><br/>
<item …>Nano Sensor</item> @ QL 200 - Skills: ME <strong>600</strong> | EE <strong>640</strong>
```

- **F4.13** With `recipe-steps` `icon-above` and `recipe-layout` `horizontal`, COMBINE
  MUST be a `<table>` without border instead, with two rows: in the second row one cell
  per use, per result and per `<strong>+</strong>` or `<strong>=</strong>` between them,
  in the order of F4.1 to F4.3; in the first row, above the cell of each item, a cell with
  its icon `<icon id="{icon}"/>`, and an empty cell above every other cell. The items
  in the second row MUST be linked without icon (F21.1).

```xml
<table>
	<tr><td><icon id="11713"/></td><td/><td><icon id="41157"/></td><td/><td><icon id="22906"/></td></tr>
	<tr><td><item …>Robot Junk</item> @ QL 107+</td><td><strong>+</strong></td><td><item …>Screwdriver</item> @ QL 10</td><td><strong>=</strong></td><td><item …>Nano Sensor</item> @ QL 200</td></tr>
</table>
```

#### F5 – ALTERNATIVES

- **F5.1** ALTERNATIVES MUST hold one entry per way of the step that needs items the
  other ways do not: these items, each in the format INGREDIENT (F6), joined with
  ` and `.
- **F5.2** The entries MUST be joined with `<br/><strong>OR</strong> `.

`OR` in capitals is the choice between ways, here and between the ways of a step (B4.5);
a plain `or` only joins sources (F18).

```xml
1× <item …>Notum Fragment</item> @ QL 1+ - drops from …<br/><strong>OR</strong> 1× <item …>Notum Chip</item> @ QL 1-100 - made with [<cmd label="recipe 104">recipe 104</cmd>]
```

#### F6 – INGREDIENT

- **F6.1** An INGREDIENT of an item MUST start with `{amount}× `.
- **F6.2** Then MUST follow the item:
  - with a given QL in the format ITEM-AT-QL (F14), with its known QL,
  - with the check on and the QL left open in the format UNKNOWN-QL (F15),
  - else in the format OVERVIEW-ITEM (F12).
- **F6.3** If every use of the item has limits that are all numbers (F16, computed ones
  included: F16.1, F16.7), and all of
  them read the same, OVERVIEW-ITEM MUST show these limits instead of the QL range of
  the item (F12.2).
- **F6.4** An item that is marked (F6.7) MUST then carry its mark (F6.8): with the
  defaults, an item that is not used up is followed by ` (not used up)`.
- **F6.5** If the item has sources, they MUST then follow after ` - `, in the format
  SOURCES (F18).
- **F6.6** The INGREDIENT of an object MUST be in the format OBJECT (F19), the one of an
  NPC in the format NPC (F20), without anything else.

```xml
1× <item …>Screwdriver</item> @ QL 10 (not used up) - sold in Basic Tradeskill Store @ QL 1-200, or made with [<cmd label="recipe 12">recipe 12</cmd>]
1× <item …>Notum Chip</item> @ QL 1-100 - made with [<cmd label="recipe 104">recipe 104</cmd>] or [<cmd label="recipe 119">recipe 119</cmd>]
```

- **F6.7** An item MUST be marked unless the style of its kind (F6.8) is `none`.
- **F6.8** The mark of an item that is not used up MUST be the one of
  `recipe-not-consumed-style`, the one of an item that is used up the one of
  `recipe-consumed-style`:

| Style | Not used up | Used up |
|---|---|---|
| `none` | no mark | no mark |
| `suffix-text` | ` (not used up)` after the item and its QL | ` (used up)` after the item and its QL |
| `parentheses` | the item and its QL in `(` and `)` | the same |
| `prefix-symbol` | `<green><emoji alt="√">✓</emoji></green> ` before the item | `<red><emoji alt="×">✗</emoji></red> ` before the item |
| `suffix-symbol` | ` <green><emoji alt="√">✓</emoji></green>` after the item and its QL | ` <red><emoji alt="×">✗</emoji></red>` after the item and its QL |

- **F6.9** A mark MUST stand after `{amount}× ` and before the sources (F6.5).
- **F6.10** The symbols MUST be `<emoji>` with the alternative texts of the table: the client
  of the classic servers cannot show `✓` and `✗`, and shows `√` and `×` instead, like the
  formats of success and error messages.

```xml
1× <item …>Screwdriver</item> @ QL 10 (not used up) - sold in …
1× (<item …>Screwdriver</item> @ QL 10) - sold in …
1× <green><emoji alt="√">✓</emoji></green> <item …>Screwdriver</item> @ QL 10 - sold in …
2× <item …>Robot Junk</item> @ QL 107+ <red><emoji alt="×">✗</emoji></red>
```

#### F7 – WORLD-ITEM

- **F7.1** A WORLD-ITEM MUST be a paragraph with the object in the format OBJECT (F19)
  or the NPC in the format NPC (F20).
- **F7.2** If the object or NPC has `notes`, they MUST follow, as the AoXML they are.

```xml
<p><strong>Control Tower</strong> @ QL 1-300</p><p>Notes of the tower</p>
```

#### F8 – LIMIT-LINE

- **F8.1** A LIMIT-LINE MUST be `<i>{side}: QL {limits}</i>`, with `{limits}` in the
  format LIMITS (F16).
- **F8.2** `{side}` MUST be `Source` or `Target`, or `Used item` in a way without a
  target.

```xml
<i>Source: QL at least 80% of the QL of the target</i>
<i>Target: QL at least the QL of the source</i>
```

#### F9 – SKILLS

The skills of a way are one line in the paragraph of the WAY, unless there are several:
then the line only says `Skills:` and a `<dl colon="false">` follows the paragraph.

- **F9.1** A way whose recipe lists no skills (no `skills`) MUST NOT have SKILLS, unless
  the check is on (F9.2).
- **F9.2** With the check on (`always_check_recipes`), a way without `skills` MUST have
  the line `Skills: <red>???</red>`.
- **F9.3** A way that needs no skills (`skills: []`) MUST have the line `Skills: none`.
- **F9.4** A way that needs one skill MUST have the line `Skill: `, the name of the skill
  (F17), a space and its value (F17), in `<strong>` unless it is `<red>???</red>`.
- **F9.5** A way that needs several skills MUST have the line `Skills:`, and after the
  paragraph an `<indent>` holding a `<dl colon="false">` with one field per skill in the
  order of the recipe: the name (F17) as `<dt>`, the value (F17) as `<dd>`.

```xml
<p>…<br/>Skills: none</p>
<p>…<br/>Skills: <red>???</red></p>
<p>…<br/>Skill: Agility <strong>375</strong></p>
<p>…<br/>Skill: Agility <red>???</red></p>
<p>…<br/>Skills:</p>
<indent><dl colon="false">
	<dt>Weapon Smithing</dt><dd>1530</dd>
	<dt>Electrical Engineering</dt><dd>4 × the QL of the target</dd>
</dl></indent>
```

- **F9.6** With `recipe-skills` `one-line`, the skills of a way that needs at least one
  MUST be one line and never a `<dl>`: `Skill: ` for one skill, `Skills: ` for several,
  then each skill as its abbreviation (F17.8), a space and its value (F17), in `<strong>`
  unless it is `<red>???</red>`, the skills joined with ` | `. The notes of F17.6 and
  F17.7 MUST NOT be shown. F9.1 to F9.3 stay as they are.
- **F9.7** With `recipe-skills` `one-line`, the line MUST be a line of the WAY
  (F1.4), unless F4.12 puts it after the last result.

```xml
<p>…<br/>Skills: ME <strong>103-150</strong> | EE <strong>80</strong></p>
<p>…<br/>Skill: ME <strong>507</strong></p>
```

### Inline formats

#### F10 – USE

- **F10.1** With the check on and the QL of the use left open, a USE MUST be in the
  format UNKNOWN-QL (F15).
- **F10.2** If the limits of the use are all numbers, the item MUST be linked (F21) in
  its known QL if there is one, else in the lowest QL of the limits, or the highest if
  there is no lowest, and be followed by ` @ QL {limits}` in the format LIMITS (F16).
  The item MUST NOT have a QL of its own after it then.
- **F10.3** Else, with a given QL, it MUST be in the format ITEM-AT-QL (F14).
- **F10.4** Else, if its limits stay relative (F16.6), the item MUST be linked (F21) in
  the lowest QL of its QL range, without a QL after it: the WAY shows its limits in a
  LIMIT-LINE (F8).
- **F10.5** Else, without limits, it MUST be in the format ITEM (F13).

```xml
<item id="235300" ql="125">Crystal Filled by the Source</item> @ QL 125+
<item id="119172/119173" ql="20">Notum Chip</item> @ QL 20-50
```

#### F11 – RESULT

- **F11.1** A result that is an item MUST be in the format ITEM-AT-QL (F14) with a given
  QL, in the format OVERVIEW-ITEM (F12) if it is a final result, else in the format ITEM
  (F13).
- **F11.2** A result that is a text MUST be that text, as inline AoXML, followed by
  ` @ QL {ql}` if its QL is the one of a side whose QL is known.
- **F11.3** Without a given QL, a result with `sameAs` MUST have the QL range of the side
  it is made in the QL of, cut to its own QL range: the QL range of that item in the
  recipe, or the one this rule gave it in an earlier step, cut to the absolute limits of
  the use; with several ways, from the lowest to the highest of them. A use of the item
  in a later step without limits of its own MUST show this QL range, too (F10.5, F13).
- **F11.4** A result with a bump (`result.ql.bump`) MUST be followed by ` (bump: `, the
  parts of F11.5 and F11.6 it has joined with `, `, and `)`; without parts it MUST NOT be
  followed by anything.
- **F11.5** A part MUST be `up to QL {y}` when the QL of the side the result is made in
  the QL of (its base) is known and a cap is, whether the cap of `maxBump` at the base or
  the pair of low and high ID of the result in the item database: the result of a combine
  always has one pair of IDs, so it cannot exist beyond the highest QL of that pair,
  however far the bump lets it climb. `{y}` is the lower of `base + cap` and that highest
  QL.
- **F11.6** A part MUST be `+{addQl} QL per {every} {skill}`, with `{skill}` the full name
  of the skill (F17.1), when `every` and `addQl` are given.
- **F11.7** The bump MUST NOT change the QLs the steps are shown in: how high a bump
  climbs with a skill the player has is not known here, so the QLs stay the ones of the
  combine (`sameAs`), and the bump is only extra information about what it can reach.

```xml
<item …>Lock Pick</item><strong> + </strong><item …>32 - 63 NCU Memory</item> @ QL 120+<strong> = </strong><item …>Disconnected NCU Memory</item> @ QL 120+
```

#### F12 – OVERVIEW-ITEM

An item with all the QLs it may have: among the ingredients and as a final result.

- **F12.1** If the QL range of the item lies within one id-pair, it MUST be linked (F21)
  in the lowest QL of the range, followed by its QL range (F12.2). Where shared limits
  replace the QL range (F6.3), that is their lowest QL: the lowest QL that is valid.
- **F12.2** The QL range MUST be ` @ QL {min}-{max}`, or ` @ QL {min}+` if `{max}` is the
  top QL of the item. An item with a fixed `ql` MUST NOT be followed by a QL.
- **F12.3** If the QL range spans more than one id-pair of the family, it MUST be the
  name of the family linked (F21) in the lowest QL of the range (or of the shared limits,
  F6.3), its QL range (F12.2), then one link per QL to link.
- **F12.4** The name of the family MUST be its group name (`item_group_names`), or the
  name of the id-pair of the item's `lowId` if the family has no group name.
- **F12.5** The QLs to link MUST be the lowest and the highest QL of each id-pair, cut to
  the QL range of the item, in ascending order, without doubles.
- **F12.6** Each of these links MUST be ` [`, the item linked (F21) in that QL with the
  QL as its text, and `]`.

```xml
<item id="150922" ql="10">Screwdriver</item>
<item id="119172/119173" ql="1">Notum Chip</item> @ QL 1-100
<item id="214286" ql="100">Sancrosanct Rifle</item> @ QL 100+ [<item id="214286" ql="100">100</item>] [<item id="214286/214287" ql="199">199</item>] […]
```

#### F13 – ITEM

An item inside a step, without a given QL.

- **F13.1** An ITEM MUST be linked (F21) in the lowest QL of its QL range.
- **F13.2** It MUST be followed by ` @ QL {min}-{max}`, or ` @ QL {min}+` if `{max}` is
  the top QL of the item. An item with a fixed `ql` MUST NOT be followed by a QL.

```xml
<item id="214286" ql="100">Sancrosanct Rifle</item> @ QL 100+
```

#### F14 – ITEM-AT-QL

An item in the QL it is needed in, with a given QL.

- **F14.1** An ITEM-AT-QL MUST be linked (F21) in its known QL, cut to its QL range.
- **F14.2** It MUST be followed by ` @ QL {ql}`, or ` @ QL {ql}+` if the QL is only the
  lowest that is enough, or ` @ any QL` if any QL of the item works: a use of
  `"ql": "any"`, a result such a use takes, and back along `sameAs` the side it is made in
  the QL of. It is linked in the lowest QL of its range (F14.1). Without a given QL, a use
  of `"ql": "any"`, and an ingredient all of whose uses are, MUST be shown this way, too.
- **F14.3** An item whose QL range lies within one id-pair whose `lowId` and `highId`
  are the same MUST NOT be followed by a QL.

```xml
<item id="214289/214290" ql="255">Rebellion Rifle</item> @ QL 255
<item id="152027/152028" ql="204">Grey Glyph of Shere</item> @ QL 204+
<item id="156020/156021" ql="1">Bio Analyzing Computer</item> @ any QL
```

#### F15 – UNKNOWN-QL

- **F15.1** An item whose QL the recipe leaves open MUST be linked (F21) in the highest
  QL of its QL range, followed by ` @ QL <red>???</red>`.

#### F16 – LIMITS

- **F16.1** A relative limit MUST be computed if the QL of the side it refers to is known:
  both the lowest and the highest QL rounded down, but never below 1. A computed lowest QL below the QL
  range of the item MUST be raised to the lowest QL of that range.
- **F16.2** A highest QL that is at least the top QL of the item MUST be left out.
- **F16.3** LIMITS MUST be `{min}-{max}` if both are numbers, and `{min}+` if the lowest
  QL is a number and the highest is a rule or left out (F16.2).
- **F16.4** A relative lowest QL MUST be `at least {rule}`, a highest QL that is no part
  of `{min}-{max}` MUST be `up to {max}` or `up to {rule}`, the two joined with `, `.
- **F16.5** A rule MUST be `{percent}% of the QL of the {source|target}`, with
  `{percent}` the factor × 100 without trailing zeros, and `the QL of the {source|target}`
  if the factor is 1.
- **F16.6** Limits with a rule that is not computed stay relative.
- **F16.7** Without a given QL, a relative limit MUST be computed from the QL range of
  the side it refers to, if that range is numbers (the item's QL range in the recipe, its
  limits, or the one F11.3 gives it): a lowest QL for the lowest QL of the range, as
  `{min}+`, a highest QL for the highest QL of the range, as `up to {max}`. Its rule stays
  as a LIMIT-LINE (F1.3).

```
125+   20-50   up to 50   20+, up to 80% of the QL of the target   at least 80% of the QL of the target   at least the QL of the source
```

#### F17 – SKILL

The name and the value of a skill. SKILLS (F9) puts them on a line or into a `<dl>`, and
emphasises the value there.

- **F17.1** The name of a skill MUST be its full name (`Skill::fullName()`) as plain
  text, without a link.
- **F17.2** A fixed value MUST be the number.
- **F17.3** A value relative to a known QL MUST be computed, rounded up.
- **F17.4** A value relative to a QL that is not known MUST be
  `{factor} × the QL of the {source|target}`, and `{factor} × the QL of the used item`
  in a way without a target; without `{factor} × ` if the factor is 1.
- **F17.5** A skill without a value MUST have the value `<red>???</red>`.
- **F17.6** A value relative to a QL that is only the lowest that is enough MUST be
  computed (F17.3) and carry the rule `({factor} × the QL of the {source|target})` as its
  note: in a `<dd>` as `note`, in the one-line form of F9.4 after the value as ` <i>…</i>`.

```xml
<p>…<br/><i>Source: QL at least 25% of the QL of the target</i><br/>Skill: Mechanical Engineering <strong>507</strong> <i>(3 × the QL of the target)</i></p>
<indent><dl colon="false">
	<dt>Mechanical Engineering</dt><dd note="(4.25 × the QL of the target)">719</dd>
	<dt>Quantum Physics</dt><dd note="(4.25 × the QL of the target)">719</dd>
</dl></indent>
```
- **F17.7** Without a given QL, a value relative to the QL of a side with such a QL
  range MUST be `{low}-{high}`, computed for the lowest and the highest QL of the range,
  with the rule as its note (F17.6).
- **F17.8** The abbreviation of a skill MUST be `Skill::abbreviation()`, as plain text.

```xml
<item …>Nano Pylon</item> @ QL 36+<strong> + </strong><item …>Rifle Weapons Construction Kit</item> @ QL 41-60<strong> = </strong>…<br/>
<i>Source: QL at least 90% of the QL of the target</i><br/>
Skill: Mechanical Engineering <strong>103-150</strong> <i>(2.5 × the QL of the target)</i>
```

#### F18 – SOURCES

- **F18.1** The sources of an item MUST be its entries in `item_sources.json`, in their
  order, then one source of the type recipe for every other recipe making the item.
- **F18.2** Sources of the same type MUST form one group, the groups in the order their
  type first appears. Sources of the type other MUST each be a group of their own.
- **F18.3** A group MUST start with the intro of its type, once:

  | Type | Intro | Source |
  |---|---|---|
  | shop | `sold in ` | `{name}` as PLACE-NAME (F24) |
  | vendor | `sold by ` | `{npc}` as PLACE-NAME (F24) |
  | drop | `drops from ` | `{name}` as PLACE-NAME (F24) |
  | dungeon | `found in ` | `{name}` as PLACE-NAME (F24) |
  | location | `found at ` | `{name}` as PLACE-NAME (F24) |
  | quest | `obtained from ` | `{name} quest` |
  | recipe | `made with ` | `[<cmd label="recipe {id}">recipe {id}</cmd>]` |
  | other | none | its text, as inline AoXML |

- **F18.4** The sources of a group MUST follow its intro, joined with `, ` and the last
  with ` or `.
- **F18.5** The groups MUST be joined with `, ` and the last with `, or `.
- **F18.6** A source with a location MUST be followed by it in the format LOCATION (F22).
- **F18.7** A source with a QL range MUST then be followed by it in the format RANGE
  (F23). It is the range of the source, not of the item.
- **F18.8** A source with `notes` MUST then be followed by them in parentheses.
- **F18.9** A source of the type location MUST NOT be followed by its location (F18.6): its
  name already says where it is.

```xml
sold in Basic Tradeskill Store @ QL 1-200
sold by <waypoint pf="6553" x="3442" y="834">Antonio Stacklund</waypoint> in Arete
drops from The Iron Golem in Nascence Wilds or The Pest, or found in Inner Sanctum
drops from <waypoint pf="1833" x="113" y="179">Augmented Cyborg Hellfury</waypoint> in Cyborg Barracks
drops from A, B or C, sold in Omni Store, or made with [<cmd label="recipe 7">recipe 7</cmd>]
obtained from Guarding the Source quest or The Last Stand quest
found at <waypoint pf="590" x="1220" y="1000">CAV</waypoint> or <waypoint pf="595" x="1635" y="2940">DAV</waypoint> (QL 70-250)
```

#### F19 – OBJECT

- **F19.1** An OBJECT MUST be its name as PLACE-NAME (F24), in `<strong>` unless it is
  a waypoint.
- **F19.2** An object with a QL range MUST then be followed by it in the format RANGE
  (F23), with the unit `QL`.
- **F19.3** An object with a location MUST then be followed by it in the format LOCATION
  (F22).

```xml
<strong>Control Tower</strong> @ QL 1-300
<waypoint pf="4005" x="1328" y="583">Chimera Monitor</waypoint> in Inferno Burning Marshes
```

#### F20 – NPC

- **F20.1** An NPC MUST be its name as PLACE-NAME (F24), in `<strong>` unless it is
  a waypoint.
- **F20.2** An NPC with a level range MUST then be followed by it in the format RANGE
  (F23), with the unit `level`.
- **F20.3** An NPC with a location MUST then be followed by it in the format LOCATION
  (F22).

```xml
<strong>Defender of the Three</strong> @ level 50+ in Temple of the Three Winds
```

#### F21 – Item link

- **F21.1** An item linked in a QL MUST be an `<item>` with the IDs of the id-pair of
  its family that QL falls in, and that QL.
- **F21.2** The text of the link MUST be the name of that id-pair, unless the rule
  linking it gives another text.
- **F21.3** An item whose id-pair is not in the item database MUST instead be
  `Item {lowId} <error>(Item not in game!)</error>`, without a link, in every format.

- **F21.4** The display of an item linked in a QL is the value of `recipe-steps` for an
  item in a Step, and the one of `recipe-ingredients` for an item in the Ingredients or
  in You also need. `{icon}` is the icon of the id-pair (`icon` in the item database).
- **F21.5** An item without an icon, the links to single QLs of a family (F12.6), and
  every item with the display `text-only`, MUST be linked as F21.1 and F21.2 say.
- **F21.6** With the display `icon-left`, the `<item>` MUST have `icon="{icon}"`.
- **F21.7** With the display `icon-only`, the `<item>` MUST have `icon="{icon}"` and
  `show="icon"`; its text stays the name, for targets without images.
- **F21.8** With the display `icon-above`, the link MUST follow `<icon id="{icon}"/>`
  and a `<br/>`, unless F4.13 puts the icon into a table. An icon above an item is never a
  link: the item below it is.
- **F21.9** Whatever F21.6 to F21.8 add, the text after the link (its QL, its mark)
  MUST stay where it is.

```xml
<item id="152027/152028" ql="100">Grey Glyph of Shere</item>
Item 100001 <error>(Item not in game!)</error>
<item id="150922" ql="10" icon="41157">Screwdriver</item> @ QL 10
<item id="150922" ql="10" icon="41157" show="icon">Screwdriver</item> @ QL 10
<icon id="41157"/><br/><item id="150922" ql="10">Screwdriver</item> @ QL 10
```

#### F22 – LOCATION

- **F22.1** A LOCATION MUST be ` in {place}`: the long name of the playfield, or the text
  of the location.
- **F22.2** A LOCATION MUST NOT show coordinates: they are in the waypoint of the name
  (F24).

#### F23 – RANGE

- **F23.1** A RANGE MUST be ` @ {unit} {min}-{max}`, ` @ {unit} {min}+` with only a
  lowest value, or ` @ {unit} up to {max}` with only a highest one.

#### F24 – PLACE-NAME

The name of something that has a place in the world: a shop, a vendor, a mob, a dungeon, an
object or an NPC.

- **F24.1** A name whose location is complete, a playfield with `x` and `y`, MUST be a
  `<waypoint>` with `pf`, `x` and `y` of the location and the name as its text.
- **F24.2** A name without a location, with a location as text, or with a playfield
  without coordinates MUST be plain text, without a link.

```xml
<waypoint pf="1833" x="113" y="179">Augmented Cyborg Hellfury</waypoint>
Basic Tradeskill Store
```

## 4 Meta recipes

- **M1** The title of the window of a meta recipe MUST be its `name`, without
  `Recipe for`.
- **M2** The window MUST hold the Header (B1), then the section "Choose a recipe"
  (M3), then the section "Notes" (B5) if the meta recipe has `notes`, without page
  breaks.
- **M3** The section `<section title="Choose a recipe">` MUST be there if the meta
  recipe has parts, or if it has no `items`.
- **M4** It MUST hold a `<ul>` with one `<li>` per part: a `<cmd>` to `recipe {id}`
  labelled with the name of the part.
- **M5** A part that is a meta recipe itself MUST be followed by ` (several recipes)`.
- **M6** A part that leaves something open MUST be followed by
  ` (<red>incomplete</red>)`.
- **M7** Without parts, the section MUST hold the paragraph
  `There are no recipes for this yet.` instead of the list.

```xml
<window title="Pocket Bosses">
	<dl>…</dl>
	<section title="Choose a recipe">
		<ul>
			<li><cmd label="Crystal Filled by the Source">recipe 1672</cmd></li>
			<li><cmd label="Pocket Boss A">recipe 1511</cmd> (several recipes)</li>
			<li><cmd label="Pocket Boss B">recipe 1512</cmd> (<red>incomplete</red>)</li>
		</ul>
	</section>
	<section title="Notes">…</section>
</window>
```

## 5 Search results

- **S1** A search with an item MUST find every recipe that has an item of the item's
  family (the item itself included), in any role.
- **S2** A hit MUST be one line: the recipe's name as a command link to `recipe {id}`
  (S9 with a QL), then its QL-NOTE (S3) or QL-LIMIT (S9), then its RESULT-LINKS (S6).
- **S3** QL-NOTE: only in a search with an item. The rows of the hit that the family
  matched, without those with the role `result`, give the QL ranges. If there are none,
  or the item's QL lies within one of them, there MUST NOT be a QL-NOTE; otherwise it
  MUST be ` (needs QL {ranges})`.
- **S4** Each range MUST be `{ql}` if its lowest and highest QL are the same, otherwise
  LIMITS (F16) of the two numbers. The ranges MUST be in ascending order, without
  doubles. Two ranges MUST be joined with ` or `; more MUST be joined with `, `, and the
  last one with `, or `.
- **S5** With exactly one hit, the reply MUST be the link of the recipe's window followed
  by its QL-NOTE and its RESULT-LINKS, in one message.
- **S6** RESULT-LINKS: only with `recipe-search-results` `show`. For every item of the
  recipe with the role `result` that is in the game, in the order of the items, the hit
  MUST get ` [{link}]`: a link to the item at the highest QL the recipe allows for it,
  with the id-pair of its family that QL falls in (F21), and the text `result`, or
  `result {n}` counting from 1 if the recipe has more than one. A meta recipe has none.
  In a search with a QL, the link MUST be at that QL if the recipe allows it for the item.
- **S7** The number at the end of a search with words is the QL of the result, and not
  searched for, unless it belongs to a name: the name of a recipe, or of an item (with
  its family), an object or an NPC of a recipe, has the last word before the number, as a
  whole word, directly followed by exactly that number. Then it is a word like the
  others. The full name of an Instruction Disc is never split.
- **S8** With a QL and exactly one hit, the reply MUST be that of `!recipe {id} {ql}`,
  a window followed by its RESULT-LINKS.
- **S9** With a QL and several hits, the title of the window MUST be
  `Recipes matching '{search}' in QL {ql} ({count})`, and a hit MUST link to
  `recipe {id} {ql}`. If the QL is outside the QL range of a final result (W5), it MUST
  link to `recipe {id}` instead, with the QL-LIMIT ` (only QL {range})`, `{range}` as in
  W5. A meta recipe MUST link to `recipe {id}`, without a QL-LIMIT.

| Search | Read as |
|---|---|
| `Jealousy Augmented 20` | `Jealousy Augmented` in QL 20 |
| `mti aleph 99` | words only: the name is `MTI Aleph 99` |
| `mti aleph 99 50` | `mti aleph 99` in QL 50 |
| `bio-material type 76` | words only: an item is `Kyr'Ozch Bio-Material - Type 76` |

```
Accelerated NCU Memory (needs QL 120+)
Accelerated NCU Memory (needs QL 1-19 or 200)
Accelerated NCU Memory (needs QL 1-19, 50-60, or 200)
Some Recipe (needs QL 17)
Kyr'Ozch Sword - Type 112 (Brawl, Dimach, Fast Attack) [result]
```

## 6 !filigree

`!filigree` shows the Filigree Rings set with a Perfectly Cut gem. There is no recipe file
for them: the bot builds the combines from the rules in `Filigree` and `FiligreeMetal`
for every gem and metal there is a ring for. The combines follow the formats of section 3
as if they were the ways of a recipe; this section only adds what `!recipe` does not have.

### G1 – The ways

- **G1.1** Each combine MUST be shown as a way with the uses, limits, results and skills
  of this table, `{metal}` being Silver, Gold or Platinum:

| Way | Source | Target | Result | Skills |
|---|---|---|---|---|
| cut | Jensen Gem Cutter, not used up | the gem | Perfectly Cut gem, QL of the target | ME 5 ×, Agility 1.9 × the target |
| wire | Wire Drawing Machine, not used up, at least 30% of the QL of the target | Liquid {metal} | {metal} Filigree Wire, QL of the target | ME × the target |
| ring | Generic Ring Template | {metal} Filigree Wire | {metal} Filigree Ring, QL of the target | ME, Agility × the target |
| set | {metal} Filigree Ring | Perfectly Cut gem, at least 80% (Platinum 85%) of the QL of the source | {metal} Filigree Ring set with a Perfectly Cut {gem}, QL of the source | ME, Agility × the source |

- **G1.2** The factors of the skills MUST be the ones of `FiligreeMetal` for the metal of
  the way.
- **G1.3** The given QL is the QL of the ring set with the gem; the known QLs of the other
  items are computed back from it like in a recipe.
- **G1.4** The liquid metals, wires and rings MUST be treated as having the QL range
  1-250 (`Filigree::MAX_QL`); the tools, gems and Perfectly Cut gems as having the QL
  range of their id-pairs. An item that exists in one QL only (Jensen Gem Cutter, Generic
  Ring Template: QL 10) counts as an item with a fixed `ql`.

### G2 – The gems

- **G2.1** `!filigree` without a gem MUST reply with a window titled `Filigree Rings`.
- **G2.2** It MUST start with the paragraph
  `Choose the gem; add a QL to get the skills for a ring of that QL.`
- **G2.3** Then MUST follow `<section title="Shadowlands">` and
  `<section title="Rubi-Ka">`, in this order, each holding one `<ul>` with one `<li>` per
  gem of that place (`Filigree::SHADOWLANDS_GEMS`; every other gem is from Rubi-Ka).
- **G2.4** The gems MUST be the ones there is a Filigree Ring with in any metal, ordered
  by name, case-insensitive and with numbers in natural order.
- **G2.5** Each `<li>` MUST be a `<cmd>` to `filigree {gem}` labelled with the gem, then
  ` ({buffs})` if the Platinum ring set with the gem buffs any skill.
- **G2.6** `{buffs}` MUST be the abbreviations of the skills it buffs
  (`Skill::abbreviation()`), ordered by skill ID, without doubles, joined with `/`.

```xml
<window title="Filigree Rings">
	<p>Choose the gem; add a QL to get the skills for a ring of that QL.</p>
	<section title="Shadowlands">
		<ul>
			<li><cmd label="Almandine">filigree Almandine</cmd> (STR/AGI)</li>
			<li><cmd label="Black opal">filigree Black opal</cmd> (AAD)</li>
		</ul>
	</section>
	<section title="Rubi-Ka">
		<ul>
			<li><cmd label="Ruby">filigree Ruby</cmd></li>
		</ul>
	</section>
</window>
```

### G3 – The window of a gem

- **G3.1** The title MUST be `Recipe for Filigree Ring set with a Perfectly Cut {gem}`,
  followed by ` (QL {ql})` with a given QL.
- **G3.2** The window MUST NOT have a Header (B1) or Ingredients (B2).
- **G3.3** Without a given QL, the window MUST start with the paragraph
  `Use <syntax>filigree {gem} &lt;ql&gt;</syntax> to get the requirements for one QL of
  the ring ([<cmd label="show">filigree {gem} 250</cmd>] for QL 250).`
- **G3.4** Then MUST follow the paragraph `The ring has the QL of the liquid
  metal. The Perfectly Cut gem has to be at least <strong>80%</strong> of the QL of the
  ring, <strong>85%</strong> for Platinum.`
- **G3.5** Then MUST follow the section Cut the gem (G3.7), then one section per metal
  there is a ring with the gem for (G3.10), in the order Silver, Gold, Platinum.
- **G3.6** A `<pagebreak/>` MUST come right before every section, and nowhere else.
- **G3.7** Cut the gem MUST be a `<section title="Cut the gem">`.
- **G3.8** Without a given QL, it MUST hold the way cut in the format WAY (F1).
- **G3.9** With a given QL, it MUST hold one way cut per QL of the Perfectly Cut gem the
  metals need, lowest QL first, each in the format WAY (F1), each preceded by its
  warnings in the format WARNING (F3). If there is more than one, the COMBINE of each
  MUST be followed by ` for {metals}`, the metals needing that QL joined with ` and `.
- **G3.10** The section of a metal MUST be a `<section title="{metal}">` holding an
  `<ol>` with one `<li>` per way wire, ring and set, in this order, each in the format
  WAY (F1).
- **G3.11** The window MUST end with the footer of W6.

Without a given QL:

```xml
<window title="Recipe for Filigree Ring set with a Perfectly Cut Almandine">
	<p>Use <syntax>filigree Almandine &lt;ql&gt;</syntax> to get the requirements for one QL of the ring ([<cmd label="show">filigree Almandine 250</cmd>] for QL 250).</p>
	<p>The ring has the QL of the liquid metal. …</p>
	<pagebreak/>
	<section title="Cut the gem">
		<p><item …>Jensen Gem Cutter</item><strong> + </strong><item …>Almandine</item> @ QL …<strong> = </strong><item …>Perfectly Cut Almandine</item> @ QL …<br/>Skills:</p>
		<indent><dl colon="false">
			<dt>Mechanical Engineering</dt><dd note="(5 × the QL of the target)">5-2000</dd>
			<dt>Agility</dt><dd note="(1.9 × the QL of the target)">2-760</dd>
		</dl></indent>
	</section>
	<pagebreak/>
	<section title="Silver">
		<ol>
			<li>
				<p><item …>Wire Drawing Machine</item><strong> + </strong><item …>Liquid Silver</item> @ QL 1+<strong> = </strong><item …>Silver Filigree Wire</item> @ QL 1+<br/><i>Source: QL at least 30% of the QL of the target</i><br/>Skill: Mechanical Engineering <strong>5-1125</strong> <i>(4.5 × the QL of the target)</i></p>
			</li>
			…
		</ol>
	</section>
	…
</window>
```

With a given QL:

```xml
<window title="Recipe for Filigree Ring set with a Perfectly Cut Black opal (QL 250)">
	<p>The ring has the QL of the liquid metal. …</p>
	<pagebreak/>
	<section title="Cut the gem">
		<p><item …>Jensen Gem Cutter</item><strong> + </strong><item …>Black opal</item> @ QL 200+<strong> = </strong><item …>Perfectly Cut Black opal</item> @ QL 200+ for Silver and Gold<br/>Skills:</p>
		<indent><dl colon="false">…</dl></indent>
		<warning><item …>Perfectly Cut Black opal</item> is needed in QL 213, but only exists in QL 1-200.</warning>
		<p><item …>Jensen Gem Cutter</item><strong> + </strong><item …>Black opal</item> @ QL 213+<strong> = </strong><item …>Perfectly Cut Black opal</item> @ QL 213+ for Platinum<br/>Skills:</p>
		<indent><dl colon="false">…</dl></indent>
	</section>
	…
</window>
```

### G4 – Short replies

- **G4.1** A gem that is a dragged item MUST be read from its name: a ring set with a
  Perfectly Cut gem gives the gem and, without a QL in the command, the QL of the ring as
  the given QL; a gem or a Perfectly Cut gem gives the gem.
- **G4.2** A given QL outside 1-250 MUST be answered without a window:
  `Filigree Rings can be made in QL <strong>1</strong>-<strong>250</strong>, not in QL
  <strong>{ql}</strong>.`
- **G4.3** A gem that matches no gem MUST be answered with
  `There is no Filigree Ring with a gem matching <kbd>{gem}</kbd>.`
- **G4.4** A gem matches the gem of the same name, case-insensitive; if there is none,
  every gem whose name contains all words of it.
- **G4.5** Several matching gems MUST be answered with a window titled
  `Filigree Rings - choose the gem`, holding a `<ul>` with one `<li>` per gem: a `<cmd>`
  to `filigree {gem}`, or `filigree {gem} {ql}` with a given QL, labelled with the gem.

## 7 !recipecfg

`!recipecfg` shows and sets the preferences of the recipe display (see Preferences).

- **C1** `!recipecfg` without arguments MUST reply with a window `Recipe display`.
- **C2** The window MUST hold one `<section>` per preference, titled with its name, in
  the order of the table in Preferences.
- **C3** A section MUST hold a `<choice inline>` with the command
  `recipecfg {preference}` and one `<option>` per value of the preference, in the order of
  the table, labelled with the value; the current value MUST be `selected`. Targets with
  dropdowns show one, the game the values next to each other, the current one without a link.
- **C4** After the sections, the window MUST hold the paragraph
  `[<cmd label="Reset to bot default">recipecfg reset</cmd>]`.
- **C5** `!recipecfg {preference} {value}` with a valid value MUST store it for the
  player and reply `B::formatSuccess()` with
  `Your recipe display now uses <strong>{value}</strong> for <strong>{preference}</strong>.`
- **C6** An unknown preference MUST be refused with `B::formatError()`:
  `There is no recipe display preference <kbd>{preference}</kbd>.`
- **C7** An invalid value MUST be refused with `B::formatError()`:
  `Valid values for <strong>{preference}</strong> are {values}.`, the values in
  `<strong>`, joined with `, ` and the last with ` and `.
- **C8** `!recipecfg reset` MUST delete every preference of the recipe display the player
  has set and reply `B::formatSuccess()` with
  `Your recipe display uses the bot's defaults again.`

```xml
<window title="Recipe display">
	<section title="recipe-layout">
		<choice command="recipecfg recipe-layout" inline>
			<option value="horizontal" selected>horizontal</option>
			<option value="vertical">vertical</option>
		</choice>
	</section>
	…
	<p>[<cmd label="Reset to bot default">recipecfg reset</cmd>]</p>
</window>
```

## 8 !arulsaba

`!arulsaba` shows the Bracelets of Arul Saba (`arulsaba.csv`, `arulsaba_buffs.csv`). The
bracelet of a kind, a number of gems and a wrist is a recipe the bot builds
(`ArulSabaRecipe`); it follows sections 1 to 3 like recipe 25, without a Header (B1.6).

### A1 – The kinds

- **A1.1** `!arulsaba` without arguments MUST reply with a window
  `Arul Saba - Choose type`, holding `<section title="Choose the type of bracer">` with a
  `<ul>` with one `<li>` per kind: `[`, a `<cmd>` to `arulsaba {name}` labelled
  `Choose QL`, `] {lesser prefix}/{regular prefix} {name}: ` and the buffs in `<strong>`.
- **A1.2** `!arulsaba {name}` MUST reply with a window
  `Types of a Arul Saba {name} bracelet`, holding one `<section>` per bracelet of the kind,
  lowest minimum level first, titled with the part of the name of its left bracelet in
  parentheses without ` - Left`, and holding one paragraph of the lines
  `Min level: <strong>{level}</strong>`, one `{skill}: <strong>+{amount}{unit}</strong>` per
  buff of the left bracelet, and `Recipe: [Left] [Right]`, the links being `<cmd>`s to
  `arulsaba {name} {gems} left` and `… right`, `{gems}` counting the sections from 0.
- **A1.3** An unknown kind MUST be answered with `B::formatError()`:
  `No Bracelet of Arul Saba (<kbd>{name}</kbd>) found.`

### A2 – The recipe of a bracelet

- **A2.1** `!arulsaba {name} {gems} {left|right}` MUST reply with the window of the
  recipe (W1-W4, W6) named `Bracelet of Arul Saba ({prefix} {name} - {n}/{n} - {Side})`,
  `{n}` being the number of gems, at least 1; 0 gems is the bracelet of the lesser prefix
  with one gem, every other number the one of the regular prefix.
- **A2.2** The steps MUST be, in this order: balance the blueprints, the first Bracelet
  Circuitry into the blueprints, with two gems or more one step for the others done once per
  further gem (F2), the silver coating, one step per gem that adds it:

| Step | Source | Target | Result | Skills |
|---|---|---|---|---|
| balance | Balance Adjuster of the wrist, used up | Unbalanced Bracelet Blueprints | Balanced Bracelet Blueprints | ME 3 ×, EE 3.2 × the target |
| socket | Bracelet Circuitry, at least 70% | the blueprints | the first Unfinished Bracelet | ME 4 ×, EE 4.2 × the target |
| sockets | Bracelet Circuitry, at least 70%, `times` one less than the gems | the first Unfinished Bracelet | the last Unfinished Bracelet, with all its circuitry | ME 4 ×, EE 4.2 × the target |
| coating | Liquid Silver, at least 70% | the last Unfinished Bracelet | Bracelet of Arul Saba | none |
| gem | the gem of the grade | the bracelet so far | the bracelet with that gem | the ME and EE of the grade |

- **A2.3** Every item is used up; "at least" is a share of the QL of the target. The
  Bracelet Circuitry and the Liquid Silver are ingredients: recipe 1703 makes one Bracelet
  Circuitry (part of recipe 25, its two uses of Nano Circuitry Wire are two items, so its
  Ingredients show each with its lowest QL), recipe 1337 the Liquid Silver; the
  Ingredients link both (F18).
- **A2.4** The blueprints, the Unfinished Bracelets and the bracelet before its gems MUST
  have the QL of the blueprints for the number of gems: 80, 80, 110, 150, 180, 200 for 0 to
  5 gems; their IDs are the ones of `ArulSabaRecipe` for the wrist. They come from the
  item data like every item; the bot has no list of its own for items missing there.
- **A2.5** The gems MUST be Arbiter Gem, Monarch Gem, Emperor Gem, Stellar Jewel and
  Galactic Jewel, in this order, with the skills ME/EE 288/306, 528/563, 937/1035,
  1665/1775 and 2100/2270; gem and bracelet after each gem are read from the item
  database by name.
- **A2.6** A kind that does not exist, or a number of gems outside 0-5, MUST be answered
  with `B::formatError()`:
  `No Bracelet of Arul Saba (<kbd>{name}</kbd> - <strong>{gems}/{gems}</strong>) found.`
- **A2.7** A gem or a bracelet missing in the item database MUST be answered with
  `B::formatError()`: `Your bot's item database is missing the gems or bracelets of this
  bracelet.`

## Open questions

**O8 – User settings** (TODO.md): icons and steps below each other are covered by the
preferences (section 7). Still open: skills under "Ingredients". Also to try: the NODROP
change (F4.4, F4.5) as a line of its own after COMBINE,
`The result becomes <red>NODROP</red>.`
