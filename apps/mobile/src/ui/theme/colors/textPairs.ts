import { colors } from './colors';
import type { ColorPair } from './pair';
import { peopleColors, peopleHues, peopleSoftFills } from './people';

/** Text a podklad, na kterém stojí, s názvem pro test a příběh. */
export type TextPair = ColorPair & { readonly name: string };

type TextName = keyof typeof colors.text;
type FillName = keyof typeof colors.fill;

/**
 * Podklady, na kterých smí stát každá barva textu. Typ vyžaduje záznam pro každou barvu
 * z `colors.text`, takže nová barva textu bez ověřeného kontrastu neprojde typovou kontrolou.
 * Šedá na Ploše tu není: má jen 4.4 : 1, popisky proto stojí na Papíru a nápověda na Ploše
 * (lišta „Zeptej se Báry“) je měkkým inkoustem.
 */
const textBackgrounds = {
  ink: ['paper', 'surface', 'surfaceSoft'],
  inkSoft: ['paper', 'surface', 'surfaceSoft'],
  gray: ['paper', 'surfaceSoft'],
  onInk: ['ink', 'inkPressed'],
  onInkSoft: ['ink'],
} as const satisfies { readonly [Name in TextName]: readonly FillName[] };

/**
 * Dvojice text/podklad, které tokeny dovolují (mimo tlačítka, ta mají vlastní registr).
 * Každá musí mít kontrast aspoň 4.5 : 1 (návrh 8b, pravidlo 6).
 */
export const textPairs: readonly TextPair[] = [
  ...(Object.entries(textBackgrounds) as [TextName, readonly FillName[]][]).flatMap(([text, fills]) =>
    fills.map((fill) => ({ name: `${text} na ${fill}`, foreground: colors.text[text], background: colors.fill[fill] })),
  ),
  ...Object.entries(colors.status).flatMap(([status, pair]) => [
    { ...pair, name: `stav ${status} na svém podkladu` },
    { ...pair, name: `stav ${status} na papíru`, background: colors.fill.paper },
  ]),
  { name: 'ink na podkladu stavu attention', foreground: colors.text.ink, background: colors.status.attention.background },
  { name: 'ink na podkladu stavu done (domluvený termín v kalendáři)', foreground: colors.text.ink, background: colors.status.done.background },
  ...peopleColors.map((pair, index) => ({ ...pair, name: `člověk ${peopleHues[index]}° na svém podkladu` })),
  ...peopleColors.map((pair, index) => ({ ...pair, background: colors.fill.paper, name: `jméno člověka ${peopleHues[index]}° na papíru (popisek v místnosti)` })),
  ...peopleSoftFills.map((background, index) => ({ foreground: colors.text.ink, background, name: `inkoust na světlém podkladu člověka ${peopleHues[index]}°` })),
  ...Object.entries(colors.category).map(([category, pair]) => ({ ...pair, name: `kategorie ${category} na svém podkladu` })),
];
