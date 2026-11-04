/** Složky červená, zelená, modrá (0–255) barvy `#rrggbb`; průhlednost `#rrggbbaa` se ignoruje. */
export function hexChannels(hex: string): readonly [number, number, number] {
  return [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16)) as unknown as readonly [number, number, number];
}

/** Krytí barvy 0–1: `#rrggbbaa` podle posledních dvou číslic, `#rrggbb` je plně krycí. */
export function hexAlpha(hex: string): number {
  return hex.length === 9 ? parseInt(hex.slice(7, 9), 16) / 255 : 1;
}

/** Složky (0–255) → `#rrggbb`, se čtvrtou složkou průhlednosti `#rrggbbaa`. */
export function channelsToHex(channels: readonly number[]): string {
  return `#${channels.map((channel) => Math.round(channel).toString(16).padStart(2, '0')).join('')}`;
}
