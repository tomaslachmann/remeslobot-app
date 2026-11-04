/** Barva v prostoru OKLCH jako v návrhu: světlost 0–1, sytost a odstín ve stupních. */
export type Oklch = { readonly l: number; readonly c: number; readonly h: number };

export function oklch(l: number, c: number, h: number): Oklch {
  return { l, c, h };
}

/**
 * OKLCH → sRGB `#rrggbb`. React Native `oklch()` neumí, proto se barvy z návrhu převádějí
 * tady a zdrojem pravdy zůstávají čísla z návrhu. Barva mimo gamut sRGB se ořízne jako
 * v prohlížeči, ve kterém vznikl návrh. Vzorce: https://bottosson.github.io/posts/oklab/
 */
export function toHex({ l, c, h }: Oklch): string {
  const a = c * Math.cos((h * Math.PI) / 180);
  const b = c * Math.sin((h * Math.PI) / 180);
  const long = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
  const medium = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
  const short = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
  const red = 4.0767416621 * long - 3.3077115913 * medium + 0.2309699292 * short;
  const green = -1.2684380046 * long + 2.6097574011 * medium - 0.3413193965 * short;
  const blue = -0.0041960863 * long - 0.7034186147 * medium + 1.707614701 * short;

  return `#${[red, green, blue].map(encode).join('')}`;
}

/** Lineární složka → 8bitová složka sRGB v šestnáctkové soustavě. */
function encode(linear: number): string {
  const clipped = Math.min(1, Math.max(0, linear));
  const gamma = clipped <= 0.0031308 ? 12.92 * clipped : 1.055 * clipped ** (1 / 2.4) - 0.055;

  return Math.round(gamma * 255)
    .toString(16)
    .padStart(2, '0');
}
