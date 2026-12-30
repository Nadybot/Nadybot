# BBML → AoXML migration progress

_Last updated: 2026-12-29 (DEV_MODULE, RELAY_MODULE, DISCORD_GATEWAY_MODULE, HIGHNET_MODULE, TRACKER_MODULE, NANO_MODULE, ORGLIST_MODULE and EVENTS_MODULE finished; 2026-12-28 ONLINE_MODULE, GUIDE_MODULE, WORLDBOSS_MODULE and MASSMSG_MODULE
finished — see "Done"; VOTE_MODULE finished
2026-12-27 — see "Done"; a fresh scan of the
modules that still emit BBML last ran 2026-12-23; IMPLANT_MODULE finished — see "Done"; RECIPE_MODULE and SKILLS_MODULE
finished — see "Done"; WEBSERVER_MODULE, MOB_MODULE, CITY_MODULE, QUOTE_MODULE,
LEVEL_MODULE, WEATHER_MODULE, WHEREIS_MODULE, EXPORT_MODULE, TRADEBOT_MODULE,
WHATLOCKS_MODULE, WHOMPAH_MODULE, SPIRITS_MODULE and BESTQL_MODULE finished
2026-12-08; NOTES_MODULE and COMMENT_MODULE with the raid comments earlier)_

**Stand:** 51 entries marked done. The "Not started" counts are BBML-marker counts of a
grepping scan (2026-12-23) and are not yet test-verified except where noted.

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
- [x] PACKAGE_MODULE — smallest full conversion, done in one round: `renderHTML()` was
      rewritten from a flat BBML-regex chain into a real HTML→AoXML tree (DOM walk,
      see decision), `package list`/`package info` are windows with sections and pagebreaks,
      the detail window's info card is a `<dl>`; dead `displayPackageDetail()` removed;
      user-typed package names became `<kbd>` incl. the 6 previously converted spots (see
      decision); tests `format: aoxml` with skip-when for the pkg server (both skip when
      pkg.aobots.org is unreachable/404, as before), 7 unit tests on the real controller
      cover the rendering (EXTRA-state paths need a DB and are not unit-tested).
- [x] PRIVATE_CHANNEL_MODULE — members/inactive/org-stats/lastonline as windows with
      sections (see decisions), rules/welcome/custom-cmd text files as windows fed by
      `Markup::importBbml()`, `removeUser()` returns `InlineContent` now (the RAID demote
      logger renders it via `Markup::plain()`), `addUser()`/`validateWelcomeMsg()` throw
      `UserException` so CONFIG's save path error-styles them; `Text::alignNumber()` percent
      column became a table cell `align: Align::Right` (like death top), `lastonline` sorts a
      flag instead of sniffing `<on>` out of built strings; `<myname>` in window/section titles
      interpolates `$this->config->main->character` (attribute values resolve no placeholders);
      tests `format: aoxml`, 54/54 pass (`checkaccess` expects became `<strong>all</strong>`),
      RAID tests re-run after the one-line caller change: 166/166.
- [x] BANK_MODULE — bank browse/search as windows with sections, items via
      `RaffleItem::displayFromIds()`, the `[ask]` link is a `<cmd>` with the `<item>` inside
      (no more `RaffleItem::toString()` here); wishlists are one `<ul>` per character section,
      fulfilments a nested `<ul>` in the wish's `<li>` (see decision); `RenderedWishlist`
      carries `list<Content>` sections for the logon tell; stored wish items go through
      `Markup::inlineBbml()` (dual parse, old quoted itemrefs unquoted first); tests
      `format: aoxml`, 51/51 pass, unit tests for `amountPrefix()`/`fulfilmentText()`.
- [x] GUILD_MODULE — lastseen/recentseen/inactivemem as windows with lists, `orghistory` as
      `<ol>` (paged with `start`, see decision), `ranks` as a `<dl>`, `maprank` and the
      orgstats numbers as tables with a right-aligned first column (like PRIVATE_CHANNEL's
      org stats), orgstats rendering moved into `GuildController::orgStats()`; refusals and
      confirmations `formatError`/`formatSuccess` with `<kbd>` for typed names; fixed the old
      `maprank … to <invalid>` reply that echoed the null enum instead of the input. Tests
      `format: aoxml`, but the YAML is `condition: orgbot` and is skipped locally (the test
      character is in no org, the org id only comes from a real org) — CI runs it; the
      org-only output is covered by unit tests in `tests/Modules/GUILD_MODULE/`.
- [x] BASIC_CHAT_MODULE — callers as one section per list (rich title with `[Clear]`), the
      callers an `<ol>`, game-client links (`/assist`, `/macro`, `/text`) as `B::client()`;
      caller history an `<ol>` of changes; groups as sections with `<ul>`; `!cmd` uses the
      `Frame` widget (42 wide), colour settings via `B::color(ColorSettingHandler::hexOf())`;
      raid-leader text (`say`, `cmd`, `tell`, topic) goes through `Markup::inlineBbml()`
      (pasted item links); rally is a `<waypoint>` (see decision), its news tile returns
      `Content` (the tile `example:` stays BBML, parked with the other examples);
      `setLeader()`/`get()`/`buildTopicMessage()`/`getAssistMessage()` return content now
      (no callers outside the module); the never-auto-callers check throws `UserException`.
      Tests `format: aoxml`, 76/76 pass (`say org` skipped, needs an org bot), unit tests for
      the rally window/tile, groups and the caller enumeration.
- [x] AI_MODULE — the AI's Markdown answer goes through AOMarkup's `MarkdownImporter`
      (`sections: true`, bot name and symbol for game links); `Botml` is gone. The module
      keeps only its own handling in `AIController::markdownReply()`: the characters the
      game cannot show, the `[[summary]]` as window title, the line-or-window choice (more
      than two lines, 300 characters, or commands used — their links only click in a
      window) and the "Commands used" footer as `B::cmd()`. The AI reads the
      output of commands as BBML (`CommandOutput`), because the importer only knows links in
      Markdown as BBML; forwarded to the user are the replies themselves. The conversation history keeps the AI's raw Markdown instead
      of the rendered string. Translations are text, the language list a `<dl>`. No YAML
      tests (all commands untestable); unit tests for `markdownReply()`.
- [x] PVP_MODULE — `NotumWarsController::renderSite()` is a section with a `<dl>` (shared by
      `!nw lc`, the attack/victory announcements, plant timers and org site lists); hot sites
      a `<ul>` per group with `<pagebreak/>` between groups; tower types, tower quantities
      and top contracts are tables; attack phases a section each with an `<ol>` of attacks;
      single attacks/victories a `<dl>` each; stats a `<ul>` per section. The `tower-own-new`
      tile returns `Content`, built from the same attack blocks (it used to cut the rendered
      BBML apart; its `example:` stays BBML, parked with the other examples). Plant timer
      alerts are stored as AoXML (see TIMERS_MODULE). Tracker pattern descriptions are flowing text now (their hard line
      breaks only served the old fixed width). Left over on purpose: `GasInfo::dump()` and
      `Gas::colored()`, debug output whose only caller (`nw test`) is commented out.
      Fixed on the way: tracker expressions that don't parse threw a plain `Exception`, so
      users only saw the generic error; `TrackerArgumentParserException` is a `UserException`
      now and marks the error position. Tests `format: aoxml`, 57/57 (one new for the parse
      error), unit tests for `TrackerArgumentParser`.
- [x] TIMERS_MODULE — timer alerts store their message as AoXML (see decision), the
      migration `MigrateAlertsToAoXml` converts the stored BBML ones; the plant timers of
      PVP, the city waves of CITY and the Gauntlet buff timers of WORLDBOSS write and read
      them the same way. `!timers` is a window with one section per timer (the name and a
      `[Remove]` link as title, a `<dl>`), durations are `<duration>`; `addTimer()` returns
      `Content` (OSController sends it, the AI tool renders it with `Markup::plain()`), the
      success check of `!timers add` no longer greps the reply text. The stopwatch times
      are a `<dl>` (`Stopwatch::render()` replaces `toString()`), the countdown lines are
      built with raw colours. Fixed on the way: `!timers view` swapped its two "not found"
      replies (a UUID was reported as an unknown name and vice versa). Tests
      `format: aoxml`, 69/69 together with CITY and WORLDBOSS, PVP 57/57; unit tests for
      the migration, the stopwatch and the countdown line.
- [x] RAID_MODULE — the raid's join popup and the raid control are windows with a `<dl>`
      (`RaidController::raidInformation()`/`controlWindow()`), the announcement line moved
      from `Raid::getAnnounceMessage()` to `RaidController::announceMessage()`; raid history,
      points logs, top raiders and the auction history are tables (deltas right-aligned and
      coloured with their sign), raid lists, checks, blocks, duals and leaders are `<ul>`s
      (the leader list follows ADMIN's `getLeaderList()` and takes its sections as they
      are), rewards a section each with a `<dl>`. `joinRaid()`/`leaveRaid()` return content.
      Auction borders and the winner layouts are `<frame>` and `<gradient>` widgets (see
      decision) and start with a line break (chat prefix rule). Raid descriptions,
      auctioned items (`DBAuction::$item`, from `RaffleItem::toAoXml()`) and points log and
      reward reasons are stored as AoXML (see decision, `StoredText`), like the comments
      of COMMENT_MODULE that `!raid notes` shows. The `raid` news tile returns
      `Content` (its `example:` stays BBML, parked with the other examples). Fixed on the
      way: `!raidblock` went on after "doesn't exist", "was removed to the raid", "haven't
      won". Tests `format: aoxml`, 171/171, unit tests for the auction layouts.
- [x] COMMENT_MODULE — comments are stored as AoXML (`StoredText`, moved to
      `Nadybot\Core\Markup` so COMMENT does not depend on RAID; migration
      `MigrateCommentsToAoXml`, the exporter converts to and from BBML). `formatComments()`
      returns blocks: a section per character (or main) with a `<ul>` of comments, which
      `!comment get/list` and `!raid notes` put into their windows. Categories are a section
      each with a `<dl>`; `!reputation` lists are `<ul>`s with the comment green or red, the
      counts a `<dl>`. Typed names and categories are `<kbd>` in the replies. Fixed on the
      way: `!comment del` never checked the write access (`checkAccess() < 0` on a bool),
      "successfully changes" typo. Tests `format: aoxml`, 40/40, RAID 171/171; unit tests
      for the comment lines and the reputation colours.
- [x] NOTES_MODULE — notes, org notes and link descriptions are stored as AoXML
      (`StoredText`, migrations per table via `StoredText::migrateColumn()`), exports and
      the org note sync to other bots carry BBML. Link URLs are stored as the plain URL
      (they were escaped twice before) and shown with `B::url()`. Notes are a section per
      author with a `<ul>`, the reminder links of the three `reminder_format`s stay inline;
      org notes and links are a `<ul>` each. The logon reminders are content now
      (`getReminderMessage()`), the reminder formats a window of sections with an example
      each; the news tile returns `Content` (its `example:` stays BBML). Tests
      `format: aoxml`, 36/36, unit tests for the note formats, reminder formats, links and
      org notes.
- [x] BESTQL_MODULE — the breakpoints are a table like the help's example (QL right-aligned,
      the pasted item at that QL in its own column); the calculation moved into
      `BestQLController::bestQL()`, which returns the reply and is unit-tested. Fixed on the
      way: `PItem` kept the client's entities in the item name (`Miy&#39;s` showed as
      `Miy&amp;#39;s` in item links), it is plain text now and `getLink()` escapes it; the
      YAML's last test was glued to the one before by a missing line break and never ran.
      Tests `format: aoxml`, 13/13.
- [x] SPIRITS_MODULE — the spirits are a `<ul>`, each with icon, item link and the
      requirements on a second line (`SpiritsController::renderSpirit()`, like the icon lists
      of ALIEN and BOSSLOOT); the requirements keep their old `Level=1` text, separated by
      commas instead of runs of spaces. Not found replies are errors, the typed search
      `<kbd>`. Tests `format: aoxml`, 20/20, a unit test for the spirit line.
- [x] WHOMPAH_MODULE — the city list is a window with a `<ul>` and the credits as `<footer>`,
      the destinations a line with a `<ul>`, the route a line joined by ` -> `; city names in
      their faction's style, neutral cities stay green (`WhompahController::cityName()`).
      "Could not find city" is an error with the typed city as `<kbd>` (no "Error!" prefix).
      Tests `format: aoxml`, 5/5, unit tests for the city colours.
- [x] WHATLOCKS_MODULE — the skill counts and the locking items are tables with a
      right-aligned first column (count, lock time) instead of `alignNumber()` and `<black>`
      padding; `prettyDuration()` became `shortDuration()`, which only drops the leading
      zero units. The skill choice is a window with a `<ul>` of commands. Tests
      `format: aoxml`, 5/5, unit tests for the durations and the choice.
- [x] WHEREIS_MODULE — every place is a section (`WhereisController::renderNpc()`, shared
      with the location windows of `!spawntime`) with `<pagebreak/>` between them;
      `Whereis::toWaypoint()` returns a `<waypoint>`, `hasLocation()` replaces the repeated
      coordinate check. Spawn times are a `<ul>`, `spawnTime()` replaces the regex cleanup of
      the formatted time. Tests `format: aoxml`, 7/7, unit tests for the time, the waypoint
      and the section.
- [x] QUOTE_MODULE — quotes are stored as AoXML like notes (`MigrateQuotesToAoXml`,
      `StoredText::fromContent()` when added, `toBbml()`/`fromBbml()` in the exporter); the
      duplicate check and the length limit use the stored form, the text search escapes the
      search like the stored text. The quote is a window with a `<dl>` and the poster's
      other quotes as a section; the tile returns content. Tests `format: aoxml`, 17/17
      (1 skipped without org), new cases for pasted items, entities and duplicates.
- [x] LEVEL_MODULE — one-liners with `B::format()`, the `!xp` range sentence is built from
      its XP/SK parts; the AXP list is a table with a header row instead of `alignNumber()`
      and `|` columns. Tests `format: aoxml`, 26/26.
- [x] WEATHER_MODULE — the details are two `<dl>`s (place, conditions) and the sources as
      `<footer>`, links as `<url>` (`linkUrls()` for the licence text), the update time as
      `<datetime>`. Tests `format: aoxml`, 3/3 (live APIs), unit tests for `linkUrls()`.
- [x] WEBSERVER_MODULE — `apiauth list` is a window with a section and `<ul>` per character
      (`[reset]`/`[remove]` as `<cmd>`, the creation time as `<datetime>`), `apiauth create` a
      window with three sections (the PEM key as lines joined by `<br>`, the wiki as `<url>`);
      typed tokens echo as `<kbd>`. `WebChatConverter` stays parked (old converter, see core
      notes). Tests `format: aoxml`, 12/12.
- [x] MOB_MODULE — every mob list is a window with one section per mob (waypoint and
      `type-key` in the title, `<pagebreak/>` between them), hags/dreads link one window per
      faction; announcements keep the waypoint in a window (game links only click in popups);
      the status is `Mob::renderStatus($now)`, the island state `HollowIsland::renderStatus($now)`
      (both unit-tested); HP lost the black-zero padding. README stays BBML (help text). Tests
      `format: aoxml`, 8/8 (live API).
- [x] CITY_MODULE — the cloak history is a table (time, action, character) in a window, the
      status messages are `InlineContent` in `CloakStatus` (logon tell, news tile as a section);
      "possible in …" is a `<duration>` without seconds (`CloakController::remaining()`, same
      text as `unixtimeToReadable($s, false)`). Tests `format: aoxml`, 15/15, unit tests for
      `remaining()`.
- [x] EXPORT_MODULE — only one-liners: errors and confirmations with the file as `<strong>`,
      typed access levels as `<kbd>`. No module tests (they would export/import the test bot).
- [x] TRADEBOT_MODULE — the colour list is a section per tradebot with a table, the colour
      picker a `<ul>` like the colour setting's. The messages of other tradebots stay
      foreign AOML (`importExternal()`); our own parts are added to the imported document
      (`B::prepend()` for "Received message from Tradebot", `B::append()` for the comments
      link), so `TradebotMsgEvent::$message` no longer carries the comments link. Fixed:
      the colour list only showed the last tradebot. Tests `format: aoxml`, 13/13.
- [x] MASSMSG_MODULE — every output goes through content now; the two MessageReceivers
      keep the string boundary of `sendMassTell()`: incoming `Content` stays content,
      incoming strings are `importBbml()`ed, the whole tell is ``B::tint()`ed with the
      `massmsgColor` setting and exported once with `Markup::bbml()` — the same
      self-contained `text://`-string `Text::makeBlob()` used to build, no manual
      paging (the opt-in popup rides on the export of its `$window->link()`).
      The result details are a `<dl>` with unstyled `<dd>`s (owner decision, see
      below), the cooldown refusal is `formatError` with `<duration>`, the
      on/off confirmations are `formatSuccess` with `B::on`/`B::off` inside,
      the news tile returns `Content` (its `example:` stays BBML, parked with the
      other examples). Tests `format: aoxml`, 15/15, unit tests for the opt-in
      link, the preference rows and the result popup.

- [x] ONLINE_MODULE — the whole online list is windows over nested sections: the
      channels (`Org Channel`, `Private Channel`, one Discord server each, one relay
      group each) are top-level sections of the window, and the group headers within
      (Spieler/Profession/Faktion, relay org/profession/channel) are their nested
      sections (owner decision — old `<highlight>` group lines became real groupings).
      The `<tab>` rows within a group are one `B::p(B::join($rows, B::br()))` per
      section, no invented bullets (owner decision). `onlineProf` mains are sections
      too; the AFK times are `<duration>` (seconds dropped like `unixtimeToReadable($s,
      false)`, see afkCheck's `is back after` with seconds), rank colours via
      `ColorSettingHandler::hexOf` + `B::color`, raw faction colours `B::style`,
      tell-to-player links `B::client('/tell …')`, icons `B::img('tdb:…')`,
      `getOrgInfo/getRankInfo/getRaidInfo/getAfkInfo` return `?InlineContent`
      (`RaidInfo` carries inline pieces), `OnlineList::$blob` became `blocks: list<Content>`
      and `getOnlineList()` returns `list<Content|string>` (the `Players Online (0)`
      reply stays a plain string) — accepted by `reply()` and `sendMassTell()` (external
      caller PRIVATE_CHANNEL). `formatData()`/`getOrgInfo()`/`getRankInfo()`/
      `getRaidInfo()`/`getAfkInfo()` are unit-tested (`tests/Modules/ONLINE_MODULE/`).
      AFK reasons stay in the database as typed and are imported when shown. Characters
      without a known profession start with `? `, their profession group is `? Unknown`.
      Hidden-mask replies are `formatError`/`formatSuccess` with `<kbd>` for the typed
      mask; `!online hidden` keeps its redundant "Hidden characters" section inside the
      window (owner decision) as a `<ul>` with `[remove]` `<cmd>`s and `<date>`. Credit
      "Written by Naturarum (RK2)" became `<footer>` (owner decision). Relay groups no
      longer carry a raw `<img>` inside the sort key: `groupRelayList()` returns
      `list<OnlineRelayGroup>` (icon alongside the plain label), sorted by label — same
      order, and mask filter now matches the plain label instead of the `<img …>`
      prefixed key (only affects masks with a `.` against profession groups, which could
      never match sanely before). Tests `format: aoxml`, 24/24, PRIVATE_CHANNEL
      (external caller, logon tell) 54/54, `composer test` clean.

- [x] GUIDE_MODULE — the `guides` topics are a window over a `<ul>` of `<cmd>`s, the guide
      files are AoXML now (`guides/*.aoxml`): the old BBML files were converted once with
      the library's `BbmlImporter` (botName 'Nadybot', symbol '!', detectTables/detectLists
      on, Fidelity::Exact — the detection on, because that is what the runtime import did;
      `<username>` in chat_commands was unknown, its text stays), the old `<header>` first
      line became an own `<h1>` line in front, and the body parses with `Markup::parse()`
      at command time; the h1 is the window title (the game renderer shows the title as the
      window's header line, so it replaces the old `makeBlob()` third-parameter header line;
      there is no extra `<h1>` in the content), and `makeBlob()`'s name stays the popup label
      via `asDocument(link:)`; the rest of a file is parsed inside that window
      (`<window id="guide" title="…">…</window>` at parse time), so a `<footer>` of the
      file is legal and hoisted to the end of the window — the owner hand-converts the
      files further to structured AoXML (sections, `<footer>`, `<url>`);
      not-found replies are `formatError` with `<kbd>`
      (owner decision).
      `processInput()` is a real BBCode→AoXML tree now (owner decision against the
      import path): `[b]`/`[i]`/colors (hex `B::color()`, names `B::style()`) wrap pieces,
      `[br]`/`[cttr]` end lines, `[ts_ts]`/`[ts_ts2]`/`[cttd]` stay `' + '`/`' = '`/`' | '`,
      `[img]` stays `' -image- '`, `[size]` and unknown tags drop, empty lines split
      paragraphs, `[center]` wraps them (`center` closes its own line); items become
      `B::item(item/itemname/itemicon — show via 'nolink' stayed meaningless, as before)`,
      `[waypoint]` a real `B::waypoint(...)` with coordinates rounded to whole numbers
      (the library's own waypoint reading is int-only; the rally precedent rounded F9
      decimals as well; a tag without valid `x`/`y`/`pf` degrades to plain label text,
      which the old build served as a broken link),
      `[url|localurl]` with a pid a `B::cmd`, others `B::url()` (what the
      importer makes of `chatcmd:///start`, and the game export writes it back the same).
      aou guides/windows: the meta fields a `<dl>`, the guide link in the window's first
      paragraph, "Powered by" footers `B::footer()`, the search result lists a `<ul>` per
      category section with `<pagebreak/>` between (owner decision) and the search in the
      reply-side suggestion stays `<strong>`
      (`!aou all …` was never a link). Unit tests: `tests/Modules/GUIDE_MODULE/`. Tests
      `format: aoxml`, 19/19 (live AOU API), composer test clean. A guide that
      cannot be fetched is reported once, and neither cached nor rendered (the old code did
      both).
      Since 2026-12-30, `BBCodeParser` reads the BBCode of AOU into a tree and `AOUConverter`
      turns it into AoXML, which replaces the conversion of single tags described above:
      real tables (stacked by row if wider than 120 characters, tables with one column are
      only layout), large lines as sections, lists, quotes, images as links. Spoilers are
      sections, because a popup cannot open another one.

- [x] WORLDBOSS_MODULE — the timers are content throughout: `formatWorldBossMessage()`
      returns `InlineContent` (one line with the waypoint window in the boss name and,
      long form, the spawntimes window at the end), `getNextSpawnsMessage()` returns the
      two blocks of the spawntimes window (a paragraph and a section over a `<ul>` of the
      next spawns), `getBossWP()` and the new `getWaypointWindow()` share that window;
      times are `<duration>`/`<datetime>` (see decision), confirmations and refusals are
      `formatSuccess`/`formatError` with `<strong>` for the boss names, `updatewb` uses
      `B::count()`. `wbdebug` is a window with a `<dl>` over one section per boss (see
      decision). The news tiles return `Content` (their `example:` stays BBML, parked
      with the other examples), the Gauntlet tile builds on `getGauntletBuffLine()`
      (`?InlineContent` now, like `gaubuff`'s shared `gauntletBuffLine()` helper).
      `gaulist` is a window over a borderless table, one row per 4 items, the cell holds
      the icon-only `B::item(show: ItemShow::Icon)` and its `[ + | <green>have</green> |
      <red>need</red> | - ]` control line (see decision); `gautrade` parses
      its `gautrade.aoxml`. Tests `format: aoxml`, 22/22 pass.

- [x] RECIPE_MODULE — rewrite instead of conversion: recipes live as presentation-neutral
      JSON (`docs/RecipeFormat.md` of Nadybot/Recipes) and are rendered at display time
      (`RecipeRenderer` per `docs/RecipeDisplay.md`): meta recipes, derived ingredients,
      item sources, QL rules, `!arulsaba`, `!discrecipe`, `!filigree`; the last txt
      recipes were converted 2026-12-15 and the tests carry `format: aoxml`. Format
      update 2026-12-23: `result.ql.bump` (unknown fields ignored by consumers, shown as
      F11.4–F11.7); the data repository's parser stays strict.

- [x] IMPLANT_MODULE — everything is windows with sections and `<dl>` field cards; the
      two-column number lists of `!implant`/`!npreq` are fields (name first now), the
      per-grade bonus lines are one field per grade (`Shiny: 44 (QL …) -> …`) and the
      QL numbers in their `<dd>` notes pad with the new `<number width="3">` widget
      (the library request of 2026-12-24 — AOMarkup already shipped it as `B::number()`),
      the requirement ranges (`400-1200 NP for Shiny`) are fields whose rich dt is the
      `B::cmd('npreq …')` link; `!ladder` renders its steps as an `<ol>` with `B::on("Add …")`/
      `B::off("Remove …")` lines, the old parenthesized QL-range duplicate is dropped (owner
      decision); item links via `Symbiant::itemLink()` (BBML `getLink()` would die inside a
      document, SKILLS precedent); `renderBlob()` returns the `WindowBuilder` now, the
      one-liners compose `$window->link(implantName(…))`; confirmations/refusals are
      `formatSuccess`/`formatError` with `<kbd>` for the typed slot/grade/skill and
      `<strong>` for data read back. Tests `format: aoxml`, 68/68. Unit tests for the
      QL maths stayed; the mago fmt gotcha (never run `mago fmt` — it is not in the
      suite and formats to spaces over nadystyle) went into agent memory, not here.

- [x] VOTE_MODULE — polls are windows: `!poll` keeps its `<on>/<off>` labels as paragraphs
      with indented `B::join(<br/>)` rows, the poll window is a `<section>` per group over a
      `B::table(border: false)` answers table (%, answer, votes — right-aligned
      numbers, the vote link in the running poll's answer cell, owner decisions: table over
      lines, newly coloured `formatError`/`formatSuccess` although BBML had none); typed
      poll ids and answers echo as `<kbd>`, data read back as `<strong>`, the custom-answer
      syntax line stays text (`<strong>your choice</strong>`); the timer announcements of
      `checkVote()` are one window per poll joined in a single document, the news tile
      returns `Content`. Questions, answers and votes are typed text, so they are stored as
      AoXML (`StoredText`, `MigratePollsToAoXml`) and exported as BBML; titles and link
      labels show them with `StoredText::plain()`, and `storedAnswer()` finds the answer a
      typed or clicked vote means. Tests `format: aoxml`.

- [x] SKILLS_MODULE — all calc commands (`aggdef`, `aimshot`, `brawl`, `burst`, `dimach`,
      `fastattack`, `fling`, `fullauto`, `mafist`, `nanoinit`, `weapon`) are windows over
      `<dl>` field cards (units via `unit:`), `aggdef`/`nanoinit` use the `<slider>` widget
      (see decision) and their credits are `<footer>`; `dimach` and `mafist` repeat the typed
      skill in a `<dl>` of its own; dimach is one `<section>` per
      profession with `B::duration()` for the recharges; mafist's profession sections carry
      the item in their rich title; `weapon` shows the special cap sentences as sections, the
      Agg/Def positions as 11 `<slider>`s (see decision) and the search list as a window with
      `[stats]` `<cmd>` links; item links are `B::item()` — the old `AODBEntry::getLink()`
      strings escaped into dead links inside AoXML (see decision). `perks` (BuffPerks) lists
      as a window of three sections with a `<p>` row + `<indent>` sub-lines per perk
      (pagebreak-hinted), the detail window one `<section>` per perk level, the skill choice
      a `<ul>` of `<cmd>`s, `AODBEntry` action links `B::item(icon:, show: ItemShow::Icon)`,
      refusals `formatError` with `<kbd>` for the typed search. Help epilogues and README
      stay BBML. Unit tests for both controllers (`tests/Modules/SKILLS_MODULE/`), tests
      `format: aoxml`, 40/40 pass. Fixed on the way: `Agg/Def` percentages were computed as
      before, no behaviour change.

- [x] EVENTS_MODULE — the events are a window with the sections "Upcoming Events" and
      "Past Events", each event a nested section (its name as title) with a `<dl>`; only
      upcoming events have the `[join]`/`[leave]` links. Names and descriptions are typed
      text, so they are stored as AoXML (`StoredText`, `MigrateEventsToAoXml`) and exported
      as BBML. Attendees are a `<ul>`, without the empty `[]` the old list showed for
      characters without alts. The tile returns `Content` (its `example:` stays BBML).
      Refusals are errors, confirmations successes; `<kbd>` brings its own quotes in plain
      text, so format strings put none around it. Tests `format: aoxml`, unit tests for the
      event window and the tile.

- [x] ORGLIST_MODULE — `orglist` is a window with a section per rank (online/total in the
      title, `<pagebreak/>` between them) and the lookup time as `<footer>`; members are
      joined lines without bullets, like ONLINE. Offline characters are grey lines of 50
      names, because pages are only split between lines. `orgmembers` has a section per first
      letter, `whoisorg` two `<dl>`s and the professions as a table with right-aligned
      numbers. `FindOrgController::formatResults()` returns the section with the found orgs,
      `sendNotReadyError()` (also used by TRACKER) replies with errors. Fixed on the way:
      percentages were cut off instead of rounded, the faction came from the org's leader
      and was unknown without one, an org without members divided by zero, unbalanced
      brackets for characters without a level or profession. Tests `format: aoxml`, unit
      tests for all four windows.

- [x] NANO_MODULE — nano rows are joined lines built by `NanoController::renderNano()`, QL
      and nano id aligned with `B::number()` (they sit inside the line, so there is no table
      cell for them); a single search result is one chat line without that padding. Nanolines
      are sections with the path and a `[see all nanos]` link as title, sub-strains nested
      sections, the lists of professions, locations and nanolines `<ul>`s of commands. The
      needed nanoskills are a `<dl>`, the credits the `<footer>`. `Nano::crystalLink()` and
      `Nano::nanoLink()` replace the BBML helpers. The `>` in titles has no colour of its own
      any more. Tests `format: aoxml`, unit tests for the search results, the nanoline and the
      best nanos.

- [x] TRACKER_MODULE — the lists are sections of joined lines like ONLINE, the online list a
      section per group with the hints as `<footer>`, the history a `<dl>` and an `<ol>` of
      events. Filters that don't parse are a `UserException`. The formats of the logon and
      logoff messages are `Setting\Template`s in AoXML with the placeholders of
      `Player::getTokens()` plus `{tl}` and `{dimension}`; `{c-name}` has the colour of the
      faction, like the attackers of PVP. `MigrateTrackerFormatToAoXml` converts stored
      formats (the BBML part with `ConvertTemplatesToAoXml::toAoXml()`) and resets those
      without an equivalent, `TrackerFormatSettingHandler` is gone. Fixed on the way: the old
      migration `MigrateToTrackerFormat` replaced the default format of new bots. Tests
      `format: aoxml`, unit tests for all lists, the filter parser, the formats and their
      conversion.

- [x] HIGHNET_MODULE — the details of a message are a window whose link is put behind the
      foreign message with `B::append()`, so only the foreign part is imported with
      `importExternal()`. `!highnet` is a static `renderInfo()`, the block commands follow
      their value in a `<dl>` with `emphasised="false"`. What is sent to Highnet stays the
      BBML/AOML string of `RoutableEvent::getData()`: that is the protocol and a matter of
      the sink phases (3–5). Tests `format: aoxml`, unit tests for the windows and filters.

- [x] DISCORD_GATEWAY_MODULE — everything shown about Discord (servers, invites, events,
      embeds, slash-commands, the link request) is built in the static `DiscordRenderer`,
      which needs no connection and has unit tests. What others write on Discord is
      read by `DiscordText`, without BBML in between (2026-12-30); emojis are `<emoji>` with
      the smiley as `alt`. The replies to Discord
      (`Discord*CommandReply`, `DiscordRouting`) already take content. Fixed on the way: the
      server choice linked to `discord invite`, which does not exist. Most commands are
      `Untestable` without a Discord connection.

- [x] RELAY_MODULE — only what the bot shows itself: the commands and windows of `relay` and
      `quickrelay`, with the components and the event configuration in the static
      `RelayRenderer`. The relay protocols exchange strings with other bots and stay as they
      are, a matter of the sink phases (3–5). Errors of the layers are `UserException`s with
      markup, their `getMessage()` is plain text for the logs and the API. The color examples
      of the relay list import the path and color of the `MessageHub` with `inlineBbml()`.
      Fixed on the way: `relay add` never showed how to hide the online messages of relays
      that share online lists. Tests `format: aoxml`, unit tests for windows and errors.
- [x] DEV_MODULE — all commands. `!demo` rewrites the links of content, too (`DemoLinks`, a
      transformer): since the first conversions it had left the links of converted modules
      alone. The body of `!httprequest` and the blobs of `!createblob` are `B::pre()`. Tests
      `format: aoxml`, unit tests for the links, the regexes and the HTTP bodies.

## Not started

_Fresh scan of 2026-12-23: BBML-marker counts of the modules whose PHP still emits
BBML (`makeBlob`, `makeChatcmd`, `<highlight>`, `<end>`, `<header2>`, `<tab>`,
`makeItem(`). Parked things are excluded from the list, but counted: the news
tile `example:` texts and the migrations are not conversion signals. The counts include them only where a module is named done
above; those modules are not repeated here._

- No module is left: IMPLANT_MODULE
      (130) has left the list 2026-12-25, VOTE_MODULE (27) 2026-12-27,
      MASSMSG_MODULE (26) 2026-12-28, WORLDBOSS_MODULE (64) 2026-12-28,
      GUIDE_MODULE (24) 2026-12-28, ONLINE_MODULE (47) 2026-12-28,
      EVENTS_MODULE (36) 2026-12-29, ORGLIST_MODULE (28) 2026-12-29,
      NANO_MODULE (53) 2026-12-29,
      TRACKER_MODULE (57) 2026-12-29,
      HIGHNET_MODULE (38) 2026-12-29,
      DISCORD_GATEWAY_MODULE (59) 2026-12-29,
      RELAY_MODULE (85) 2026-12-29,
      DEV_MODULE (49) 2026-12-29.
- The leftovers are done (2026-12-29): the `popular-commands` tile of USAGE, and
      `GasInfo::dump()` of PVP_MODULE with the `nw test` command, which stays commented out.
- The `example:` of `#[NCA\NewsTile]` is AoXML (2026-12-29), without a fallback for BBML:
      it is a major version (owner decision). Notes above that call them BBML are outdated.
      The API sends AoXML, too.
- [x] Core: the regex converters of CONSOLE and DISCORD are gone (2026-12-29), strings are
      imported by `Markup` like everywhere else; the `debug` modifier and the ALTS tiles
      send content
- [x] Core: the route filters `if-matches`, `if-has-prefix` and `change-message` work on
      AoXML (2026-12-29, owner decision), through `FilteredMessage`; stored ones are
      converted by `ConvertRouteFiltersToAoXml`, `BbmlFilters` finds what is left.
      `remove-popups` (`PopupRemover`) and `if-not-command` work on the document, too.
- [x] Core: the messages of online events (`Routing\Events\Base::$message`) are documents,
      and `MessageHub::renderPath()`/`renderSource()` return inline content (2026-12-29,
      owner decision). The relay protocols of BBML bots convert when they send
      (`BbmlWire`), `RelayProtocolTest` pins what is on the wire.
- [x] Core: `RoutableMessage::getData()` returns the content (`getMarkup()` is gone) and
      `MessageHub::getTextColor()` a plain `#RRGGBB` or null (2026-12-29, owner decision).
      Highnet and the relays export to BBML when they send (nadynative version 2: AoXML).
- [x] BAN, RAID_MODULE, PRIVATE_CHANNEL_MODULE: the reasons of bans, raid blocks and the
      channel lock are stored as AoXML (`StoredText`, 2026-12-29), synced and exported
      as BBML. They were shown as plain text since the conversion, with the tags of
      pasted items.
- [x] WHEREIS_MODULE: the answers in `whereis.csv` are AoXML (2026-12-29), show them
      with `WhereisController::answer()`.
- [x] LOOT_MODULE: items and comments of `raid_loot.csv` and the loot history are always
      AoXML (`StoredText`, 2026-12-29), `MigrateLootHistoryToAoXml` converts older
      entries.
- [x] NEWS_MODULE: news are stored as AoXML (`StoredText`, 2026-12-29); sync, export,
      and the API of the webserver still use BBML.
- [x] BASIC_CHAT_MODULE: the topic is stored as AoXML (`StoredText`, 2026-12-29), also
      in the topic events.
- [x] BANK_MODULE: the items of wishes are stored as AoXML (`StoredText`, 2026-12-29).
- [x] GUILD_MODULE: the logon and logoff messages (preferences `logon-msg` and
      `logoff-msg`) are stored as AoXML (`StoredText::fromContentWithTags()`);
      the export still uses BBML.
- [x] FUN_MODULE: fun texts (CSV files, custom greetings, custom death messages) are
      AoXML (`StoredText`, `FunController::splitCondition()`, 2026-12-29).
- [x] Texts of admins (2026-12-29, owner decision): `welcome_msg_string` (keeps its
      `<link>…</link>`) and `startpage_startmsg` are AoXML templates; the files for
      welcome, rules, raid rules, and custom commands are read by `DocumentFiles`,
      which decides by the extension: `.aoxml` is AoXML, `.txt` BBML.

`Content`-only imports (DEV_MODULE, MASSMSG_MODULE, DISCORD_GATEWAY_MODULE, …) are
reply-infrastructure type hints, not conversion signals.

## Deferred

_Seed entries as: module — reason — what would unblock it._

(nothing)

## Decisions

- **2026-12-30** The web UI and the API use AoXML (`Markup::webAoXml()`, with `WebBinder`): only core
  elements, every `<cmd>` has a label. `nadyui/src/nadybot/aoxml.ts` reads it (whitespace,
  paragraphs, titles), `AOMessage.vue` renders it. UI and bot are built from the same commit, so there
  is no version of the format. `WebChatConverter` only adds the colours of the path.
- **2026-12-30** Descriptions of commands, settings, events and help topics are plain text
  everywhere; only the docblocks of command handlers (their help) are AoXml.
- **2026-12-30** The READMEs of the modules are `README.aoxml`, `README.txt` is BBML for modules of
  others. The API gives the web UI their text, HTML-escaped (`ConfigController::getModuleDescription()`).
- **2026-12-30** Replies show commands with the symbol of the permission set mapping they came
  through, links always send the symbol of tells (`CommandSymbol`, `Markup::shown()`). The two
  access error messages are AoXml templates.
- **2026-12-30** The type of a command's parameter decides how typed text is read: `string` is
  readable text, `InlineContent` keeps items, `PCommandLine` keeps the
  command as it came in. `StoredText::fromAoml()` is gone. Two PHPStan rules in
  `tests/PHPStan/` check it; see the `command-parameters` skill. The web UI and the API
  send plain text with `itemref://` links (`CommandText::fromPlainWithItems()`).

_Log dated, newest first; only decisions not already covered by `SKILL.md`._

- 2026-12-28 (WORLDBOSS) — Owner decisions of the round: the "ago" line
  `last spawn 7h 13m ago` (the old hand-computed `<grey>` text) is `<duration>`
  now (`<duration seconds/>` 1:1 for `time() - $timer->spawn`, inside the
  kept `<grey>`); `wbdebug` renders one section per boss over a `<dl>` where
  the times are `B::datetime()`, the spawn interval `B::duration()` and
  `Precise` `B::on('yes')`/`B::off('no')` (raw `<green>yes<end>` gone); the
  gaulist inventory is a `B::table(border: false)` with one `<tr>` per 4 items
  whose cells each hold the icon-only item link (`B::item(…, show:
  ItemShow::Icon)` — the old `makeItem` with an image as text) as one block
  and the `[ + | <green>have</green> | <red>need</red> | - ]` control
  paragraph as the second (the owner picked a cell of two blocks over the old
  icon-line/control-line rows). Boss names in confirmations/refusals are
  `<strong>` (data from the BOSS_MAP, never `<kbd>` — the typed command word
  is the alias, not the name), the Gauntlet-portal and countdown times are
  `B::duration()`, `niceTime()`/`tmTime()` keep their custom `D, H:i T (d-M-Y)`
  format as text (`<datetime>` would render the bot's `Util::date()` format).

- 2026-12-28 (MASSMSG) — The per-player lines of the "Messaging details" popup are a
  `<dl>` with `emphasised: false` (owner decision): unstyled values keep their old
  statuses, `<red>blocked by preferences</red>`/`<green>read in chat|org|sent</green>`
  stay `B::red`/`B::green`. The cooldown refusal is `B::formatError` with the wait as
  `<duration>`; the `massmsgs`/`massinvites` on/off confirmations are `B::formatSuccess`
  with `B::on('again receive')`/`B::off('no longer receive')` inside the slot (owner
  decision: keep the on/off colour, still a confirmation); the coloured current-state
  label of the preference windows and the news tile is `B::on`/`B::off` 1:1 (the
  unavailable-cmd widget was rejected: the old `[<on>On<end>]` stays visible).

- 2026-12-28 (MASSMSG) — The mass-tell path hands `Content` straight to
  `sendMassTell()`: the announcement (user text `importBbml()`ed per the sink rule,
  tinted with `massMessageColor()` = `ColorSettingHandler::hexOf($this->massmsgColor)`),
  the routed message and the tell document (`B::append(…, ' :: ', optInPopup)`) are
  separate documents, and the sink renders and paginates (`max_blob_size`) itself —
  no `Markup::bbml()` export in the module (an earlier draft exported a
  makeBlob-style string for parity with the old hand-built tell; dropped for the
  sink path, a behaviour difference only in paging over-long messages). Receiver
  input: `Content` goes into the document as it is, strings are `importBbml()`ed
  (what the old sink parse would have done), anything else returns `false` like
  before. The receivers inject `Markup` — no `Registry::getInstance()` next to
  injected dependencies (see AGENTS.md conventions).

- 2026-12-25 (IMPLANT) — `<dl>` instead of number-column tables for all two-column
  lists (owner decision after reviewing the table sketch): "Ability: 404" beats the
  old `404 Ability` order, the per-grade bonus lines are one field per grade
  (`Shiny:  44  (QL 147 - QL 150) -> 306 / 720`) with the QL range in the `<dd>`'s
  `note:`. Numbers inside a note have no cell/field alignment to ride on, so they
  pad themselves: `<number width="3">98</number>` (`B::number($n, width: 3)`), the
  widget requested on 2026-12-24 and shipped in AOMarkup meanwhile — one line per
  row carries its own width where sections would otherwise separate the rows and
  every number runs unpadded. The requirement ranges (`400-1200 NP for Shiny`) use
  the same widget (width 4) and put the `npreq …` link as the field's name. The
  `npreq` list is one field per cluster with the tradeskill as the dd `unit:`.

- 2026-12-25 (IMPLANT) — `!ladder` layout (owner decision): the steps are an `<ol>`,
  one `<li>` per grade change, a replace step carries `B::off("Remove … QL x")` and
  `B::on("Add … QL x")` in one item; the old parenthesized "duplicate QL" after the
  add line is dropped; `Add`/`Remove` lines are coloured whole, the requirement
  remainder stays plain. Old refusals that had no markup ("Base treatment must be at
  least 11.") are `B::formatError` now; the threshold number is `<strong>`.

- 2026-12-24 (SKILLS/ITEMS) — Non-AI perks are light red everywhere (the old `#FF6666`,
  exactly the theme's Light Red), decided with the owner: `<strong>` in `!whatbuffs`
  did not fit. The colour rule was a temporary raw `B::color('#FF6666')` and is now the
  semantic expansion styles `B::aicolor(…)`/`B::slcolor(…)` that AOMarkup shipped on
  request: `BuffPerksController::renderPerkEntry()` and ITEMS'
  `WhatBuffsController::formatPerkBuffs()` use them (unit tests `WhatBuffsPerkTest`,
  the SKILLS colour test); `SettingTheme` falls them through to the library defaults
  (`#00DE42`/`#FF6666`, no dedicated settings).
- 2026-12-23 (SKILLS) — The agg/def and nano-init bars are the library's `<slider>` widget,
  not hand-built green/red `l`-bars: `getAggdefBar()` is gone. `aggdef`/`nanoinit` pass
  `left/ right/ marker` as plain text (`2910 DEF`, `AGG 570`, `You: 1000`).
- 2026-12-23 (SKILLS) — The 11 Agg/Def position lines of `!weapon` are 11 `<slider>`s, one
  per 10% step (decided with the owner, a table lost the bars): `left: 'DEF'`,
  `right: "AGG {init}  ({percent}%)"`. The old `Text::alignNumber()` padding is dropped.
- 2026-12-23 (SKILLS) — `AODBEntry::getLink()` and `ItemSearchResult::getLink()` return
  BBML strings that escape into dead links inside an AoXML document
  (`<dd>&lt;a href='itemref://…'&gt;`). Item links are `B::item(low, high, ql, name)`
  everywhere in the module, the icon line `B::item(…, icon:, show: ItemShow::Icon)`.
  These `getLink()` helpers stay for the not-yet-converted modules only.

- 2026-12-08 (RAID) — Announcement layouts are widgets: `<frame>` got `color` (raw
  colour, `#RRGGBB` or `rainbow`) and `title` (one rule with the title, no bottom rule),
  and `<gradient>` colours text with a `style` (`rainbow`) or blends `from`/`to`. A style
  puts its emoji on both sides as `<emoji alt="">🌈 </emoji>`, the spaces going with the
  emoji (AOMarkup keeps them since 2026-12-08): the game shows the colours, Discord the
  emojis, HTML both. A rainbow frame has 🌈 around its rule lines in Discord. A
  generic `<style>` was rejected (it is CSS in HTML), a `<rainbow>` element for not being
  reusable. The auction uses the raffle's frame look: 70 characters, indented content.

- 2026-12-08 (RAID) — What users type and the bot stores (raid descriptions, auctioned
  items, points log and reward reasons) is stored as AoXML, like the timer alerts: the
  game client sends AOML (`<`, `>` and `&` as entities, pasted items as `itemref://`
  links), `StoredText::fromContent()` imports it at the command, `StoredText::display()`
  shows it. The migration `MigrateStoredTextToAoXml` converts the stored BBML; the
  exporters convert to BBML on export and from BBML on import. Item links in reasons
  stay, so reasons are not forced to plain text.

- 2026-12-07 (TIMERS) — Timer alerts (`Alert::$message`) are AoXML: producers write
  `Markup::aoxml($content)`, consumers read `Markup::parse($alert->message)`. Stored BBML
  is migrated, there is no dual parse. The export format (`ExportAlert::$message`, shared
  with other bots) stays BBML: `TimersExporter` converts on export and import.

- 2026-12-07 (PVP) — Lists paged by the database (`!nw attacks`, `!nw victory`) keep their
  page navigation as the first paragraph of the window: `<<<   Page N   >>>`, the arrows as
  `B::cmd()` to the previous/next page, `<<<` as plain text on page 1, no `>>>` on the last
  page. This is paging of the query, not of the message size.
- 2026-12-07 (BASIC_CHAT) — Links that run a command of the game client (`/assist`,
  `/macro`, `/text`) are `B::client($command, $label)`, never `B::cmd()`. Waypoints are
  `B::waypoint()`, which takes whole coordinates: rally coordinates from F9 (`2091.6`) are
  rounded (`2092`), as the rally sync event already did.
- 2026-12-07 (GUILD) — A paged log keeps its numbering across pages: `B::ol($offset + 1)`.
  Alternating highlight of whole entries (old `recentseen` zebra stripes) is layout and is
  dropped; list items separate the entries now.
- 2026-12-07 (BANK) — Sub-rows that belong to one row (the fulfilments of a wish, old
  `<tab><tab><grey>…`) are a nested `<ul>` inside that row's `<li>`
  (`B::li(B::p($line))->add($nestedList)`), not extra lines in the item and not an
  `B::indent()`. Amounts that are already shown as remaining in `wish show`/`wish search`
  (the old code overwrote `amount` with the remainder) stay that way — parity, not a bug.
- 2026-12-07 (review of the weekend rounds) — A `<dd>` value is already emphasised, so
  field values carry no `B::strong()`; a plain addition in brackets after a value is the
  `unit` (`B::dd($rank, unit: "({$id})")`), which stays unemphasised. `B::join()` is only
  for lists (its default separator is `', '`); concatenation is `B::p(...)`/`B::text(...)`.
  Number columns that were `Text::alignNumber()` are table cells (`B::td($n, align:
  Align::Right)`), never the BBML string inside `B::text()`. Stored BBML that users typed
  (news) goes through `Markup::inlineBbml()` with a `strip_tags()` fallback. Entries with a
  second line (loot search: item, then winners) are one `<li>` each.
- 2026-12-07 — A command reference in a reply without a window (startpage "get started")
  becomes a popup link with the `<cmd>` inside, like FUN's `[take part]`.

- 2026-12-06 (PRIVATE_CHANNEL) — `<myname>` does not resolve in window/section *titles*:
  attribute values are plain text (AoXML §3.4), and the game renderer escapes the title, it
  does not resolve placeholders in it. Titles that the old blob filled from `<myname>`
  interpolate `$this->config->main->character` instead — `"<myname>'s rules"`,
  `Members of <myname>`, the welcome `<link>` label and the custom-cmd first line (which
  intentionally keeps `<myname>` in the body) all get the name substituted in the title
  only. In content, `B::myname()`/`B::symbol()` stay placeholders.
- 2026-12-06 (PRIVATE_CHANNEL) — `removeUser()` now returns `InlineContent` (`B::formatError`
  /`B::formatSuccess`) and takes `bool $typedName=false`: `members del <char>` echoes the
  typed (normalized) name in `<kbd>`, `members remall <main>`'s per-alt window rows echo
  database names in `<strong>`. The one unconverted caller (`RaidController` demote logger)
  renders it with `Markup::plain()` — same plain text `strip_tags()` gave the log. Refusals
  that came as `Exception` + `getMessage()` (`addUser()`, `validateWelcomeMsg()`) are
  `UserException` now, so `CommandManager`/`SettingsController` reply them through
  `markup->error()` — the same `<error>` styling `B::formatError()` would give; "X is already
  a member" became a `UserException` too instead of a returned highlighted line.
- 2026-12-06 (PRIVATE_CHANNEL) — file-based blobs (`data/rules.txt`, `data/raidrules.txt`,
  `data/welcome.txt`, custom text-file commands) keep their files as-is and ship to the sink
  as AoXML: the window body is `Markup::importBbml($content)` (the old code passed the raw
  file string through the BBML sink, so this is the same parse, just done in the module).
  The welcome message's `<link>…</link>` setting text is split by the same regex, the pieces
  come back as `Markup::inlineBbml($prefix)` around `B::document(…, $window->link(), …)`,
  with `Markup::importBbml()` as fallback when a piece is more than one line (inline pieces
  drop blocks; the fallback splices them as blocks).
- 2026-12-06 (PRIVATE_CHANNEL) — `lastonline`'s old sort fed built lines through
  `uasort(str_contains('<on>'))`; now each row is `[bool $online, InlineContent]` sorted by
  the flag before rendering (`B::join($rows, B::br())` in a `B::p`, no tab rows existed).
- 2026-12-06 (PRIVATE_CHANNEL) — one row per org in `count org` keeps the FUN death-top
  rule: `Text::alignNumber(…, 3)` percent column → `B::table(border: false)` with the cell
  `align: Align::Right`, percent and `%` together in the left cell so the row reads
  `100% Team Rainbow - …` like before; guild name stays `<strong>`, `member(s)`/`average
  level` stay plain text after the number piece.
- 2026-12-06 (PRIVATE_CHANNEL) — `B::li()` only exists inside a `B::ul()`/`B::ol()`: a list
  item outside a list makes no sense, so `LiBuilder` is rightly not `Content` (no library
  request). Following the DISC precedent: per-row pagebreak-hinted rows
  (`members inactive`) are one `B::p()` each between `B::pagebreak()`s inside the section;
  real bullet rows (`members remall`, old literal `- ` prefix) go through
  `B::ul()->addItem(…)` — and the tab-rows of `!members` became `B::join($rows, B::br())`
  like WHOIS's name history, no invented bullets.
- 2026-12-06 (PACKAGE) — `renderHTML()`, the package server's HTML→markup translator, is a
  real AoXML tree builder now (DOMDocument walk), replacing the flat BBML-regex chain:
  `<h1>` → `B::section(title:)`, paragraphs → `B::p()`, `<ul>`/`<ol>` → real lists,
  `<pre>` → `B::pre()` (whitespace kept — the old chain dropped it), em/code/strong →
  `B::i`/`B::strong`, links → `B::u(B::blue(...))` without href (parity: the old chain
  also discarded the URL; the game cannot follow http), `<blockquote>` → `>> ` prefix,
  unknown tags are transparent containers whose text (and known inline children) are kept.
  Rendering deviates visibly from the old blob on purpose: real lists and section indent
  instead of `<tab>*` lines. Whitespace handling: pushes collapse runs to one space and
  `trimTextPieces()` trims at the edges and around line breaks.
- 2026-12-06 (PACKAGE) — kbd rule applied *retroactively* to the error paths converted in
  an earlier round (which had used `<strong>`): every echo of a user-typed package/module
  name (and a user-requested version in a refusal) is `<kbd>` now ("did you really mean
  this?"), while data read back from the server/DB/filesystem stays `<strong>` (installed
  version, missing extensions, paths, Nadybot's own version). Success confirmations
  (`<kbd>{package}</kbd> <strong>{version}</strong> installed successfully`) follow the
  same split. Deviation: the upgrade line skips the old `from (empty)` artifact when the
  installed version was unknown (`<kbd>{package}</kbd> successfully upgraded to X`).
- 2026-12-06 (PACKAGE) — The module tests depend on the live pkg API, which currently
  answers 404 everywhere (SPAWNTIME_MODULE no longer exists). Following the WHOIS
  precedent, the expects were migrated to the AoXML shape (`Details for …` window title,
  `<section title="SPAWNTIME_MODULE">`) and skip-when extended so a missing/changed
  server skips instead of failing ("No such module", HTTP/empty-response errors,
  connection errors). In the current environment both tests skip (TLS to
  pkg.aobots.org fails), like they did before the conversion; the rendering is pinned by
  7 new unit tests (`tests/Modules/PACKAGE_MODULE/PackageControllerTest.php`) that run
  the real `renderPackageList()`/`renderHTML()`/`getPackageDetail()` against the
  AoXmlSerializer. Test config gotcha noted: PHP configs load through `tmpfile()` in
  /tmp, so `__DIR__` in a derived test config points to /tmp — use absolute paths.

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
  if ever needed, would be a feature of `<ol>`/`<ul>` itself and a library request. (Superseded on
  2026-12-07: the round-up counts rounds, one `<li>` per round with its two attacks.)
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
- 2026-12-06 (seed): status seeded from AGENTS.md and SKILL.md; their reference lists
  disagreed (HELPBOT/`!history`/GSP vs NEWS/LOOT/RAFFLE) and were merged into "Done".
  Everything beyond the reference modules is unverified.
