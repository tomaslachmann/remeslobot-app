import { colors, type TextColor } from '../../theme';

/**
 * Stav koule: slovo, barva slova, velikost koule a jestli se koule hýbe. Slovo je vždy u
 * stavu, koule sama stav neříká (8b, pravidlo 3). Velikost podle prototypu návrhu (mluví
 * 1.12, poslouchá 0.92, jinak 1); hýbe se, jen když Bára mluví („Identita“). Tmavý Žár má
 * text „poslouchá“ a „mluví“ (8a), ostatní stavy jsou inkoust.
 */
export type OrbStateLook = {
  readonly word: string;
  readonly foreground: TextColor;
  readonly scale: number;
  readonly moves: boolean;
};

/** Registr stavů koule; nový stav = nový záznam, koule se podle stavu nevětví. */
export const orbStates = {
  speaking: { word: 'mluví', foreground: colors.text.emberDark, scale: 1.12, moves: true },
  silent: { word: 'mlčí', foreground: colors.text.ink, scale: 1, moves: false },
  listening: { word: 'poslouchá', foreground: colors.text.emberDark, scale: 0.92, moves: false },
  awaitingConsent: { word: 'čeká na souhlas', foreground: colors.text.ink, scale: 1, moves: false },
} as const satisfies Record<string, OrbStateLook>;

export type OrbState = keyof typeof orbStates;

export const orbStateNames = Object.keys(orbStates) as OrbState[];
