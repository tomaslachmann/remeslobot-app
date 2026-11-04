/**
 * Kontrastní poměr dvou barev `#rrggbb` podle WCAG 2.2 (1 : 1 až 21 : 1).
 * https://www.w3.org/TR/WCAG22/#dfn-contrast-ratio
 */
export function contrastRatio(foreground: string, background: string): number {
  const [lighter, darker] = [luminance(foreground), luminance(background)].sort((x, y) => y - x);

  return (lighter + 0.05) / (darker + 0.05);
}

/** Nejmenší kontrast textu v aplikaci (návrh 8b, pravidlo 6). */
export const minimumTextContrast = 4.5;

function luminance(hex: string): number {
  const [red, green, blue] = [1, 3, 5].map((start) => linear(parseInt(hex.slice(start, start + 2), 16) / 255));

  return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function linear(channel: number): number {
  return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
}
