/**
 * Stav koule: slovo, velikost koule a jestli se koule hýbe. Slovo je vždy u stavu, koule
 * sama stav neříká (8b, pravidlo 3); je inkoustem jako v kartách 8c (rozhodnutí zakladatele
 * k #424). Velikost podle prototypu návrhu (mluví 1.12, poslouchá 0.92, jinak 1); hýbe se,
 * jen když Bára mluví („Identita“).
 */
export type OrbStateLook = { readonly word: string; readonly scale: number; readonly moves: boolean };

/** Registr stavů koule; nový stav = nový záznam, koule se podle stavu nevětví. */
export const orbStates = {
  speaking: { word: 'mluví', scale: 1.12, moves: true },
  silent: { word: 'mlčí', scale: 1, moves: false },
  listening: { word: 'poslouchá', scale: 0.92, moves: false },
  awaitingConsent: { word: 'čeká na souhlas', scale: 1, moves: false },
} as const satisfies Record<string, OrbStateLook>;

export type OrbState = keyof typeof orbStates;

export const orbStateNames = Object.keys(orbStates) as OrbState[];
