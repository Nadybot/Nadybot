import { shallowRef } from "vue";
import { LinkTemplates } from "@/nadybot/types/stats";

/** Where items and icons link to, as configured in the bot. Without it, there are no links. */
const templates = shallowRef<LinkTemplates | null>(null);

export function applyLinks(links: LinkTemplates): void {
  templates.value = links;
}

export function itemUrl(id: string, ql: string): string | null {
  return fill(templates.value?.item, { id, ql });
}

export function nanoUrl(id: string): string | null {
  return fill(templates.value?.nano, { id });
}

export function iconUrl(icon: string): string | null {
  return fill(templates.value?.icon, { icon });
}

function fill(
  template: string | null | undefined,
  values: Record<string, string>
): string | null {
  if (!template || !/^https?:\/\//i.test(template)) {
    return null;
  }
  return template.replace(/\{(\w+)\}/g, (_, name) =>
    encodeURIComponent(values[name] ?? "")
  );
}
