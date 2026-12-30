/**
 * Reads the AoXML the bot sends, and makes a simple tree of it
 *
 * AoXML is XML, so the browser parses it. What is left to do are its rules for
 * whitespace: a line break in the source is a line break, an empty line
 * separates paragraphs, and indentation means nothing. The format is described
 * in docs/AoXML.md of nadybot/aomarkup.
 *
 * The bot replaces widgets and placeholders before it sends a message, so only
 * the core elements are left.
 */

/** A line break in the source, everything else of `Inline` has none, except in a `<pre>` */
export const BREAK = "\n";

export type Inline = string | Element;

/** Several inline nodes make a paragraph, everything else is a block element */
export type Block = Inline[] | Element;

export interface AoWindow {
  id: string;
  title: string;
  content: Element;
}

const BLOCKS = new Set([
  "section",
  "dl",
  "table",
  "ul",
  "ol",
  "indent",
  "quote",
  "h1",
  "h2",
  "h3",
  "center",
  "right",
  "pre",
  "hr",
  "pagebreak",
  "keep",
  "repeat",
  "footer",
]);

const parser = new DOMParser();

/** The root element of a message. A message that is no XML is shown as text. */
export function parseAoXml(aoxml: string): Element {
  const document = parser.parseFromString(
    `<message>${aoxml}</message>`,
    "text/xml"
  );
  if (document.getElementsByTagName("parsererror").length == 0) {
    return document.documentElement;
  }
  console.warn("Cannot parse this message", aoxml);
  return parseAoXml(escapeAoXml(aoxml));
}

export function escapeAoXml(text: string): string {
  return (
    text
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      // Characters that XML does not allow at all
      // eslint-disable-next-line no-control-regex
      .replace(/[\x00-\x08\x0B\x0C\x0E-\x1F\uFFFE\uFFFF]/g, "")
  );
}

/** The windows of a message */
export function windowsOf(message: Element): AoWindow[] {
  return Array.from(message.children)
    .filter((child) => child.nodeName == "window")
    .map((child) => ({
      id: child.getAttribute("id") ?? "",
      title: child.getAttribute("title") ?? "",
      content: child,
    }));
}

/** The text of a message without its windows, e.g. for a notification */
export function plainText(message: Element): string {
  const copy = message.cloneNode(true) as Element;
  windowsOf(copy).forEach((window) => window.content.remove());
  copy.querySelectorAll("cmd").forEach((cmd) => {
    cmd.textContent = cmd.getAttribute("label") ?? cmd.textContent;
  });
  return (copy.textContent ?? "").replace(/[ \t]*\n[ \t]*/g, "\n").trim();
}

/** The command of a `<cmd>` the way the bot expects it: items are links */
export function commandOf(cmd: Element): string {
  return Array.from(cmd.childNodes)
    .map((node) => {
      if (!(node instanceof Element) || node.nodeName != "item") {
        return node.textContent ?? "";
      }
      const [low, high] = itemIds(node);
      const ql = node.getAttribute("ql");
      return `<a href="itemref://${low}/${high}/${ql}">${node.textContent}</a>`;
    })
    .join("");
}

/** The low and the high id of an `<item>` */
export function itemIds(item: Element): [string, string] {
  const ids = (item.getAttribute("id") ?? "").split("/");
  return [ids[0], ids[1] ?? ids[0]];
}

/** The content of an element with block content */
export function blocksOf(element: Element): Block[] {
  const blocks: Block[] = [];
  const footers: Block[] = [];
  let paragraph: Inline[] = [];
  let joinNext = false;

  const endParagraph = () => {
    const content = trim(paragraph);
    paragraph = [];
    if (content.length == 0) {
      return;
    }
    const last = blocks[blocks.length - 1];
    if (joinNext && Array.isArray(last)) {
      last.push(BREAK, ...content);
    } else {
      blocks.push(content);
    }
    joinNext = false;
  };

  element.childNodes.forEach((node) => {
    if (isText(node)) {
      normalise(node.data)
        .split(/\n{2,}/)
        .forEach((part, index) => {
          if (index > 0) {
            endParagraph();
          }
          paragraph.push(...lines(part));
        });
    } else if (!(node instanceof Element) || node.nodeName == "window") {
      return;
    } else if (!BLOCKS.has(node.nodeName)) {
      paragraph.push(node);
    } else {
      endParagraph();
      if (node.nodeName == "pagebreak") {
        // The paragraphs around it are one paragraph if there is no new page
        joinNext = true;
        return;
      }
      joinNext = false;
      (node.nodeName == "footer" ? footers : blocks).push(node);
    }
  });
  endParagraph();
  // It is always shown at the end, wherever it is in the source
  return [...blocks, ...footers];
}

/** The content of an element with inline content */
export function inlineOf(element: Element, trimmed = false): Inline[] {
  const nodes: Inline[] = [];
  element.childNodes.forEach((node) => {
    if (isText(node)) {
      nodes.push(...lines(normalise(node.data)));
    } else if (node instanceof Element) {
      nodes.push(node);
    }
  });
  return trimmed ? trim(nodes) : nodes;
}

/**
 * The content of a `<pre>`, in which every space and line break counts
 *
 * Only the line breaks after `<pre>` and before `</pre>` do not.
 */
export function preformattedOf(element: Element): Inline[] {
  const nodes: Inline[] = [];
  element.childNodes.forEach((node) => {
    if (isText(node)) {
      let text = node.data;
      if (node === element.firstChild) {
        text = text.replace(/^\r?\n/, "");
      }
      if (node === element.lastChild) {
        text = text.replace(/\r?\n[ \t]*$/, "");
      }
      nodes.push(text);
    } else if (node instanceof Element) {
      nodes.push(node);
    }
  });
  return nodes;
}

/**
 * The title of a section, and its other blocks
 *
 * The title is an attribute, or the first heading if it has links or colours.
 */
export function sectionOf(section: Element): {
  title: Inline[];
  blocks: Block[];
} {
  const title = section.getAttribute("title");
  const blocks = blocksOf(section);
  if (title !== null) {
    return { title: title == "" ? [] : [title], blocks };
  }
  const first = blocks[0];
  if (first instanceof Element && ["h2", "h3"].includes(first.nodeName)) {
    return { title: inlineOf(first, true), blocks: blocks.slice(1) };
  }
  return { title: [], blocks };
}

/** The alignment of every cell of a table: its own, or the one of its header */
export function alignmentsOf(rows: Element[]): string[][] {
  const columns: Record<number, string> = {};
  return rows.map((row) => {
    let column = 0;
    return Array.from(row.children).map((cell) => {
      const colspan = colspanOf(cell);
      const own = cell.getAttribute("align");
      const inherited = colspan == 1 ? columns[column] : undefined;
      if (cell.nodeName == "th" && colspan == 1 && own !== null) {
        columns[column] = own;
      }
      column += colspan;
      if (cell.nodeName == "th") {
        return own ?? "left";
      }
      return own ?? inherited ?? "left";
    });
  });
}

export function colspanOf(cell: Element): number {
  return Math.max(1, Number(cell.getAttribute("colspan") ?? 1) || 1);
}

function isText(node: Node): node is Text {
  // CDATA sections are text, too
  return node instanceof Text;
}

/** Spaces next to line breaks are indentation, and several spaces are one */
function normalise(text: string): string {
  return text.replace(/[ \t\r]*\n[ \t\r]*/g, "\n").replace(/[ \t]+/g, " ");
}

function lines(text: string): Inline[] {
  const nodes: Inline[] = [];
  text.split("\n").forEach((line, index) => {
    if (index > 0) {
      nodes.push(BREAK);
    }
    if (line != "") {
      nodes.push(line);
    }
  });
  return nodes;
}

/** Remove what only separates the content from the tags around it, but no `<br/>` */
function trim(nodes: Inline[]): Inline[] {
  const isSpace = (node: Inline) =>
    typeof node == "string" && /^[ \n]*$/.test(node);
  let start = 0;
  let end = nodes.length;
  while (start < end && isSpace(nodes[start])) {
    start++;
  }
  while (end > start && isSpace(nodes[end - 1])) {
    end--;
  }
  return nodes.slice(start, end);
}
