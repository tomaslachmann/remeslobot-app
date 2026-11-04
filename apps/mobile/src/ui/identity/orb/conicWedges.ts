import { channelsToHex, hexChannels } from '../../theme/colors/hex';

/** Výseč kuželového přechodu: úhly ve stupních po směru hodin od dvanácti a její barva výplně. */
export type ConicWedge = { readonly from: number; readonly to: number; readonly fill: string };

/**
 * Kuželový přechod (CSS `conic-gradient(from 0deg, …)`) jako výseče. React Native ani SVG
 * kuželový přechod neumí; výseče se pak rozmažou, takže hrany mezi nimi nejsou vidět.
 * Barvy jdou rovnoměrně dokola a poslední navazuje zpět na první, jako v návrhu.
 */
export function conicWedges(ring: readonly string[], count: number): ConicWedge[] {
  const step = 360 / count;

  return Array.from({ length: count }, (_, index) => ({
    from: index * step,
    to: (index + 1) * step,
    fill: colorAt(ring, (index + 0.5) / count),
  }));
}

/** Barva přechodu v místě 0–1 dokola, míchaná v sRGB jako v prohlížeči. */
export function colorAt(ring: readonly string[], position: number): string {
  const scaled = position * ring.length;
  const index = Math.floor(scaled) % ring.length;
  const [from, to] = [hexChannels(ring[index]), hexChannels(ring[(index + 1) % ring.length])];
  const share = scaled - Math.floor(scaled);

  return channelsToHex(from.map((channel, place) => channel + (to[place] - channel) * share));
}
