<script lang="ts">
import { defineComponent, h, VNode, VNodeChild } from "vue";
import ProfessionIcon from "@/components/ProfessionIcon.vue";
import {
  alignmentsOf,
  Block,
  blocksOf,
  BREAK,
  colspanOf,
  commandOf,
  Inline,
  inlineOf,
  itemIds,
  preformattedOf,
  sectionOf,
} from "@/nadybot/aoxml";
import { iconUrl, itemUrl, nanoUrl } from "@/utils/links";

/** The numbers of the professions in the names of the game's icons */
const PROFESSIONS: Record<string, string> = {
  1: "Soldier",
  2: "Martial Artist",
  3: "Engineer",
  4: "Fixer",
  5: "Agent",
  6: "Adventurer",
  7: "Trader",
  8: "Bureaucrat",
  9: "Enforcer",
  10: "Doctor",
  11: "Nano-Technician",
  12: "Meta-Physicist",
  14: "Keeper",
  15: "Shade",
};

/** Elements that HTML has as well */
const TAGS: Record<string, string> = {
  strong: "strong",
  code: "strong",
  selected: "strong",
  syntax: "strong",
  match: "mark",
  kbd: "kbd",
  u: "u",
  i: "i",
};

const STYLES = new Set([
  ...["on", "off", "neutral", "omni", "clan", "unknown", "aicolor", "slcolor"],
  ...["header", "header2", "header3", "error", "success", "black", "white"],
  ...["yellow", "blue", "green", "red", "orange", "grey", "cyan", "violet"],
]);

/** Shows the content of an AoXML element: a message, a window or a help text */
export default defineComponent({
  name: "AOMessage",

  props: {
    content: {
      type: Element,
      required: true,
    },
  },

  emits: ["run-command", "open-popup"],

  setup(props, { emit }) {
    const inline = (nodes: Inline[]): VNodeChild[] =>
      nodes.map((node) => {
        if (node === BREAK) {
          return h("br");
        }
        return typeof node == "string" ? node : inlineElement(node);
      });

    const action = (content: VNodeChild[] | string, run: () => void): VNode =>
      h(
        "a",
        { class: "triggers-action", role: "button", onClick: run },
        content
      );

    const link = (url: string | null, content: VNodeChild[]): VNode =>
      url === null
        ? h("span", content)
        : h("a", { href: url, target: "_blank", rel: "noopener" }, content);

    const icon = (id: string | null, title = ""): VNode | null => {
      const src = id && /^\d+$/.test(id) ? iconUrl(id) : null;
      return src === null
        ? null
        : h("img", { class: "aom-icon", src, alt: title, title });
    };

    const image = (source: string | null, alt = ""): VNode | null => {
      if (source && /^https:\/\//i.test(source)) {
        return h("img", {
          class: "aom-web-image",
          loading: "lazy",
          referrerpolicy: "no-referrer",
          src: source,
          alt: alt || "Image",
        });
      }
      const [kind, name] = (source ?? "").split(":", 2);
      if (kind == "rdb") {
        return icon(name);
      }
      const match = /^GFX_GUI_ICON_PROFESSION_(\d+)$/.exec(name ?? "");
      return match && PROFESSIONS[match[1]]
        ? h(ProfessionIcon, { profession: PROFESSIONS[match[1]] })
        : null;
    };

    const item = (element: Element): VNode => {
      const ql = element.getAttribute("ql") ?? "1";
      const show = element.getAttribute("show");
      const name = element.textContent || `QL ${ql}`;
      const itemIcon =
        show == "text" ? null : icon(element.getAttribute("icon"), name);
      return link(
        itemUrl(itemIds(element)[0], ql),
        itemIcon && show == "icon"
          ? [itemIcon]
          : [
              itemIcon,
              itemIcon ? " " : "",
              ...(element.textContent ? inline(inlineOf(element)) : [name]),
            ]
      );
    };

    const inlineElement = (element: Element): VNodeChild => {
      const name = element.nodeName;
      const content = () => inline(inlineOf(element));
      if (TAGS[name]) {
        return h(TAGS[name], { class: `aom-${name}` }, content());
      }
      if (STYLES.has(name)) {
        return h("span", { class: `aom-${name}` }, content());
      }
      switch (name) {
        case "br":
          return h("br");
        case "color": {
          const color = element.getAttribute("value") ?? "";
          return h(
            "span",
            { style: /^#[0-9a-f]{6}$/i.test(color) ? { color } : {} },
            content()
          );
        }
        case "item":
          return item(element);
        case "nano":
          return link(nanoUrl(element.getAttribute("id") ?? ""), content());
        case "char":
          return h("span", { class: "aom-char" }, content());
        case "cmd": {
          const label = element.getAttribute("label") ?? element.textContent;
          if (element.getAttribute("unavailable") == "true") {
            return h("span", { class: "aom-black" }, label ?? "");
          }
          return action(label ?? "", () =>
            emit("run-command", commandOf(element))
          );
        }
        case "client": {
          // Only the game can run it
          const title = element.getAttribute("command") ?? undefined;
          return h("span", { class: "aom-client", title }, content());
        }
        case "waypoint": {
          const [x, y] = ["x", "y"].map((key) => element.getAttribute(key));
          const text = content();
          return h(
            "span",
            {
              class: "aom-waypoint",
              title: `/waypoint ${x} ${y} ${element.getAttribute("pf")}`,
            },
            text.length > 0 ? text : `${x}x${y}`
          );
        }
        case "url": {
          const url = element.getAttribute("href") ?? "";
          const text = element.textContent ? content() : [url];
          // Never run scripts from a message
          return /^https?:\/\//i.test(url)
            ? link(url, text)
            : h("span", { title: url }, text);
        }
        case "popup":
          return action(content(), () =>
            emit("open-popup", element.getAttribute("window"))
          );
        case "img":
          return image(
            element.getAttribute("src"),
            element.getAttribute("alt") ?? ""
          );
        case "icon":
          return icon(element.getAttribute("id"));
        case "emoji": {
          const alt = element.getAttribute("alt");
          return h(
            "span",
            alt ? { role: "img", "aria-label": alt } : { "aria-hidden": true },
            element.textContent ?? ""
          );
        }
        default:
          return content();
      }
    };

    /** A single paragraph needs no element of its own */
    const flow = (blocks: Block[]): VNodeChild[] =>
      blocks.length == 1 && Array.isArray(blocks[0])
        ? inline(blocks[0])
        : blocks.map(block);

    const list = (element: Element): VNode => {
      const start = element.getAttribute("start");
      return h(
        element.nodeName,
        { class: "aom-block", ...(start === null ? {} : { start }) },
        Array.from(element.children).map((entry) =>
          h("li", [
            image(entry.getAttribute("icon")),
            entry.hasAttribute("icon") ? " " : "",
            ...flow(blocksOf(entry)),
          ])
        )
      );
    };

    const table = (element: Element): VNode => {
      const rows = Array.from(element.children);
      const alignments = alignmentsOf(rows);
      const border = element.getAttribute("border") == "true";
      const spacing = element.getAttribute("spacing") ?? "0";
      return h(
        "table",
        {
          class: [
            "aom-block",
            "aom-table",
            {
              "aom-border": border,
              [`aom-spacing-${spacing}`]: spacing != "0",
            },
          ],
        },
        h(
          "tbody",
          rows.map((row, r) =>
            h(
              "tr",
              Array.from(row.children).map((cell, c) =>
                h(
                  cell.nodeName == "th" ? "th" : "td",
                  {
                    colspan: colspanOf(cell),
                    class: `aom-align-${alignments[r][c]}`,
                  },
                  flow(blocksOf(cell))
                )
              )
            )
          )
        )
      );
    };

    const fields = (element: Element): VNode => {
      const ddFirst = element.getAttribute("dd-first") == "true";
      const horizontal = element.getAttribute("flow") == "horizontal";
      const values = Array.from(element.children).filter(
        (child) => child.nodeName == "dd"
      );
      const numeric =
        !horizontal &&
        values.every(
          (value) =>
            /^[\d.,]+$/.test(valueText(value).trim()) &&
            // Right-aligned, these would push the numbers to the left
            !value.hasAttribute("unit") &&
            splitNote(value)[1].length == 0
        );
      return h(
        "dl",
        {
          class: [
            "aom-block",
            "aom-fields",
            {
              "aom-dd-first": ddFirst,
              "aom-flow": horizontal,
              "aom-no-colon": element.getAttribute("colon") == "false",
              "aom-numeric": numeric,
            },
          ],
        },
        Array.from(element.children).map((child) => {
          if (child.nodeName == "dt") {
            return h("dt", inline(inlineOf(child, true)));
          }
          const [content, notes] = splitNote(child);
          const unit = child.getAttribute("unit");
          return h("dd", [
            child.getAttribute("emphasised") == "false"
              ? h("span", inline(content))
              : h("strong", inline(content)),
            unit === null ? null : ` ${unit}`,
            notes.length > 0 ? " " : null,
            notes.length > 0 ? h("i", inline(notes)) : null,
          ]);
        })
      );
    };

    const block = (node: Block): VNodeChild => {
      if (Array.isArray(node)) {
        return h("p", { class: "aom-block" }, inline(node));
      }
      switch (node.nodeName) {
        case "section": {
          const { title, blocks } = sectionOf(node);
          const nested = node.parentElement?.closest("section");
          return h("section", { class: "aom-block" }, [
            title.length > 0 ? h(nested ? "h6" : "h5", inline(title)) : null,
            h(
              "div",
              {
                class: { "aom-indent": node.getAttribute("indent") != "false" },
              },
              flow(blocks)
            ),
          ]);
        }
        case "h1":
        case "h2":
        case "h3":
          return h(
            { h1: "h4", h2: "h5", h3: "h6" }[node.nodeName] as string,
            { class: "aom-block" },
            inline(inlineOf(node, true))
          );
        case "ul":
        case "ol":
          return list(node);
        case "table":
          return table(node);
        case "dl":
          return fields(node);
        case "hr":
          return h("hr", { class: "aom-block" });
        case "pre":
          return h(
            "div",
            { class: "aom-block aom-pre" },
            // Line breaks are text here, so they are no <br>
            preformattedOf(node).map((part) =>
              typeof part == "string" ? part : inlineElement(part)
            )
          );
        case "quote":
          return h(
            "blockquote",
            { class: "aom-block aom-quote" },
            flow(blocksOf(node))
          );
        case "footer":
          return h(
            "footer",
            { class: "aom-block aom-footer" },
            inline(inlineOf(node, true))
          );
        default:
          return h(
            "div",
            { class: ["aom-block", `aom-${node.nodeName}`] },
            flow(blocksOf(node))
          );
      }
    };

    return () => flow(blocksOf(props.content));
  },
});

/** The value of a `<dd>`, and its note */
function splitNote(dd: Element): [Inline[], Inline[]] {
  const isNote = (node: Inline): node is Element =>
    node instanceof Element && node.nodeName == "note";
  const nodes = inlineOf(dd, true);
  const attribute = dd.getAttribute("note");
  return [
    nodes.filter((node) => !isNote(node)),
    attribute !== null
      ? [attribute]
      : nodes.filter(isNote).flatMap((note) => inlineOf(note)),
  ];
}

function valueText(dd: Element): string {
  return splitNote(dd)[0]
    .map((node) => (typeof node == "string" ? node : node.textContent))
    .join("");
}
</script>

<style lang="scss">
.triggers-action {
  color: #5798f9;
  text-decoration: underline;

  &:hover {
    color: #397fe6;
    cursor: pointer;
  }
}

.aom-block {
  margin: 0;

  & + .aom-block {
    margin-top: 1rem;
  }

  // An indented block belongs to the line above it
  p + &.aom-indent {
    margin-top: 0;
  }
}

section.aom-block > h5,
section.aom-block > h6 {
  margin-bottom: 0;
}

.aom-indent {
  padding-left: 1.5rem;
}

.aom-center,
.aom-align-center {
  text-align: center;
}

.aom-right,
.aom-align-right {
  text-align: right;
}

.aom-pre {
  white-space: pre-wrap;
}

.aom-quote {
  border-left: 3px solid #c3c3c3;
  padding-left: 0.75rem;
}

.aom-footer {
  font-style: italic;
}

.aom-table {
  th,
  td {
    padding: 0 1rem 0 0;
    vertical-align: top;
  }

  &.aom-border {
    th,
    td {
      border: 1px solid #777;
      padding: 0 0.5rem;
    }
  }

  @each $level in 1, 2 {
    &.aom-spacing-#{$level} {
      th,
      td {
        padding-right: 1rem + 1rem * $level;
      }

      // Like in the game, a header row stays with its data
      td {
        padding-bottom: 0.75rem * $level;
      }

      &:not(.aom-border) tr:last-child > td {
        padding-bottom: 0;
      }

      &.aom-border {
        th,
        td {
          padding: 0.375rem * $level (0.5rem + 0.5rem * $level);
        }
      }
    }
  }
}

.aom-fields {
  display: grid;
  grid-template-columns: max-content 1fr;
  column-gap: 0.75rem;

  dt {
    grid-column: 1;
    font-weight: inherit;

    &::after {
      content: ":";
    }
  }

  dd {
    grid-column: 2;
    margin: 0;
  }

  &.aom-no-colon dt::after {
    content: "";
  }

  &.aom-numeric {
    grid-template-columns: max-content max-content;

    dd {
      text-align: right;
    }
  }

  &.aom-dd-first {
    grid-template-columns: max-content 1fr;
    grid-auto-flow: row dense;

    dt {
      grid-column: 2;

      &::after {
        content: "";
      }
    }

    dd {
      grid-column: 1;
      text-align: right;
    }
  }

  &.aom-flow {
    display: block;

    dt,
    dd {
      display: inline;
    }

    dt::after {
      content: ": ";
    }

    &.aom-no-colon dt::after {
      content: " ";
    }

    dd::after {
      content: "\2003\2003";
    }
  }
}

// Always the size of an icon in the game, even while it loads or if it is missing:
// without inline-block, some browsers show only the text of a missing image
.aom-icon {
  display: inline-block;
  width: 48px;
  height: 48px;
  object-fit: contain;
  overflow: hidden;
}

.aom-web-image {
  max-width: 100%;
  height: auto;
}

// It only keeps the space
.aom-black {
  opacity: 0;
  user-select: none;
}

.aom-kbd {
  background: none;
  color: inherit;
  font: inherit;
  padding: 0;

  &::before,
  &::after {
    content: "'";
  }
}

.aom-match {
  background: none;
  color: #ff0000;
  padding: 0;
}

.aom-client,
.aom-waypoint {
  border-bottom: 1px dotted;
}

// The default colours of the bot, applyColors() sets the ones of its settings
@each $name,
  $color
    in (
      "white": #ffffff,
      "yellow": #ffff00,
      "blue": #8cb5ff,
      "green": #00de42,
      "red": #ff0000,
      "orange": #fca712,
      "grey": #c3c3c3,
      "cyan": #00ffff,
      "violet": #8f00ff,
      "on": #00de42,
      "off": #ff6666,
      "neutral": #e6e1a6,
      "omni": #00ffff,
      "clan": #f79410,
      "unknown": #ff0000,
      "aicolor": #00de42,
      "slcolor": #ff6666,
      "header": #ffff00,
      "header2": #fca712,
      "header3": #ffffff
    )
{
  .aom-#{$name} {
    color: var(--aom-#{$name}, #{$color});
  }
}

strong.aom-selected {
  color: #ffff00;
}
</style>
