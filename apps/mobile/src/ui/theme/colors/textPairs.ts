import { baraColors } from './bara';
import { baseColors, controlColors } from './base';
import { peopleColors, peopleHues } from './people';
import { statusColors } from './status';

/** Text a podklad, na kterém stojí. */
export type TextPair = { readonly name: string; readonly foreground: string; readonly background: string };

/**
 * Dvojice text/podklad, které tokeny dovolují (mimo tlačítka, ta mají vlastní registr).
 * Každá musí mít kontrast aspoň 4.5 : 1 (návrh 8b, pravidlo 6). Šedá na Ploše tu není:
 * má jen 4.4 : 1, popisky proto stojí na Papíru.
 */
export const textPairs: readonly TextPair[] = [
  { name: 'inkoust na papíru', foreground: baseColors.ink, background: baseColors.paper },
  { name: 'inkoust na ploše', foreground: baseColors.ink, background: baseColors.surface },
  { name: 'inkoust na vyplněném poli', foreground: baseColors.ink, background: controlColors.surfaceSoft },
  { name: 'měkký inkoust na papíru', foreground: controlColors.inkSoft, background: baseColors.paper },
  { name: 'šedá na papíru', foreground: baseColors.gray, background: baseColors.paper },
  { name: 'šedá na vyplněném poli', foreground: baseColors.gray, background: controlColors.surfaceSoft },
  { name: 'papír na inkoustu', foreground: baseColors.paper, background: baseColors.ink },
  { name: 'tmavý Žár na papíru', foreground: baraColors.emberDark, background: baseColors.paper },
  ...Object.entries(statusColors).flatMap(([status, color]) => [
    { name: `stav ${status} na svém podkladu`, foreground: color.foreground, background: color.background },
    { name: `stav ${status} na papíru`, foreground: color.foreground, background: baseColors.paper },
  ]),
  ...peopleColors.map((color, index) => ({
    name: `člověk ${peopleHues[index]}° na svém podkladu`,
    foreground: color.foreground,
    background: color.background,
  })),
];
