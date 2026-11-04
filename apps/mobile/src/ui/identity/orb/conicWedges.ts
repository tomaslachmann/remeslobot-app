import { gradientColorAt } from '../../theme';

/** Výseč kuželového přechodu: úhly ve stupních po směru hodin od dvanácti a její barva výplně. */
export type ConicWedge = { readonly from: number; readonly to: number; readonly fill: string };

/**
 * Kuželový přechod (CSS `conic-gradient(from 0deg, …)`) jako výseče. React Native ani SVG
 * kuželový přechod neumí; výseče se pak rozmažou, takže hrany mezi nimi nejsou vidět.
 * Barvy jdou rovnoměrně dokola a poslední navazuje zpět na první, jako v návrhu; barva výseče
 * je barva přechodu v jejím středu (sdílený `gradientColorAt`, míchání v sRGB jako prohlížeč).
 */
export function conicWedges(ring: readonly string[], count: number): ConicWedge[] {
  const step = 360 / count;
  const stops = [...ring, ring[0]].map((color, index) => ({ color, at: index / ring.length }));

  return Array.from({ length: count }, (_, index) => ({
    from: index * step,
    to: (index + 1) * step,
    fill: gradientColorAt(stops, (index + 0.5) / count),
  }));
}
