/** Show styles like `<on>` in the colors that are configured in the bot */
export function applyColors(colors: Record<string, string>): void {
  Object.entries(colors).forEach(([style, color]) => {
    // The component AOMessage has the default colors
    document.documentElement.style.setProperty(`--aom-${style}`, color);
  });
}
