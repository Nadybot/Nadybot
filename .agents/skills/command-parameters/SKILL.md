---
name: command-parameters
description: Which PHP type a parameter of a Nadybot command must have, and how text that players typed is escaped, read, stored and searched. Use this whenever a method with #[NCA\HandlesCommand] is added or changed, when a command takes free text, items or another command, when something sets CmdContext::$message or creates a CmdContext, when typed text shows up as "&lt;" or "&amp;" or as a raw item link, and when PHPStan reports nadybot.typedText or nadybot.commandMessage.
---

# Parameters of commands

The game client escapes `&`, `<` and `>` in everything a player types. The only tags in a
command are the links of pasted items:

```
wish add <a href="itemref://1/2/300">Tara &amp; Pande</a> &lt;3
```

This is the format of `CmdContext::$message`, whatever the command came from. Aliases and the
regular expressions of parameters are matched against it. `CommandArguments` then makes the
arguments of the handler out of it. **What a handler gets depends only on the type of the
parameter; a handler never decodes anything itself.**

| Type | Gets | Use it for |
|---|---|---|
| `string` | readable text (`a < b`), an item is only its name | searches, names, ids, anything without items |
| `InlineContent` | text with the pasted items, typed tags stay text | reasons, notes, news, announcements |
| `PItem` | exactly one item | commands about an item |
| `PCommandLine` | the text as it came in | running or storing a command (`!runas`, aliases), or taking a list with items apart (`!raffle`, `!poll`) |
| `int`, `float`, `bool`, enums, other `Param` classes | the converted value | |

```php
public function searchCommand(CmdContext $context, string $search): void
// B::format('Nothing matches <kbd>{search}</kbd>.', search: $search)

public function banCommand(CmdContext $context, PCharacter $who, InlineContent $reason): void
// B::text('Reason: ', $reason), StoredText::fromContent($reason)

public function runasCommand(CmdContext $context, PCharacter $character, PCommandLine $command): void
// $context->message = $command();   shown to someone: (string)$command
```

A command that takes an item *or* text has two handlers, the one with `PItem` first (see
`FiligreeController`). Attributes like `NonGreedy` and `WordStr` work for `string` and
`InlineContent`, not for classes.

## Rules

- Never read a `string` argument as markup. `<red>` in it is what the player typed, and
  `<a href="chatcmd://…">` would become a link that runs a command. The builders escape it.
- Exceptions, both only for tags without attributes or for administrators:
  `StoredText::fromContentWithTags()` (logon and logoff messages) and
  `CommandText::toTemplate()` (template settings).
- `$context->message` and `new CmdContext(message: …)` need escaped text. For plain text (a
  console, Discord, a new source) use `CommandText::fromPlain()`, for an item
  `CommandText::item()`, for a parameter `PCommandLine`.
- A class that extends `ParamClass\Base` gets the escaped text and reads it itself, with
  `CommandText::toPlain()` if it can have such characters.

## Database

- Texts with items are stored as AoXML: `StoredText::fromContent()`, shown with
  `StoredText::display()`. To search in such a column, escape the search first:
  `CommandText::fromPlain($search)`, because `&` is `&amp;` in it.
- Everything else is stored as the readable `string`. Old rows are converted with
  `StoredText::migrateColumn(…, convert: CommandText::toPlain(...))`.
- Aliases are stored as they were typed, because they are commands.

## PHPStan rules

`composer test` and GitHub run two rules of our own (`tests/PHPStan/`):

- `nadybot.typedText`: everything that reads markup or decodes entities (`inlineBbml()`,
  `importBbml()`, `StoredText::fromBbml()`, `html_entity_decode()`, …) is only allowed in the
  places listed in `TypedTextRule`.
- `nadybot.commandMessage`: the message of a `CmdContext` must come from a `PCommandLine`, from
  `CommandText`, or be written in the code (`CommandMessageRule`).

If one of them reports a command, change the type of the parameter. Only extend the lists for
text that no player typed in a command (files, relays, exports), with the reason. The rules do
not follow a text through the code, so check where it comes from.

## Tests

In a module's YAML tests, write commands like the game client: `&lt;red&gt;`, and items as
links. Test free text at least with `&lt;red&gt;x&lt;/red&gt;` and with an item.
