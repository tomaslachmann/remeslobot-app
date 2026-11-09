import { motion } from '@/ui/theme';

/**
 * Stav koule: slovo, velikost koule, jestli se koule hýbe a jakým tempem. Slovo je vždy u stavu, koule
 * sama stav neříká (8b, pravidlo 3); je inkoustem jako v kartách 8c (rozhodnutí zakladatele
 * k #424). Velikost podle prototypu návrhu (mluví 1.12, poslouchá 0.92, jinak 1); hýbe se,
 * jen když Bára mluví („Identita“), když poslouchá nahrávání („Hlas · nahrávání“) a když přemýšlí (návrh 35).
 */
export type OrbStateLook = {
  readonly word: string;
  readonly scale: number;
  readonly moves: boolean;
  /** Tempo dýchání a otáčení, když se koule hýbe. */
  readonly tempo: OrbTempo;
};

export type OrbTempo = {
  readonly breathe: number;
  readonly spin: number;
  /** Kam koule dýchá; bez něj z klidu o `motion.orbBreathe`. */
  readonly breathScale?: readonly [number, number];
  /** O kolik ms později se rozdýchá. */
  readonly startAfter?: number;
};

const calm = motion.orbTempo.calm;
const THINKING_WORD = 'přemýšlí';

/** Registr stavů koule; nový stav = nový záznam, koule se podle stavu nevětví. */
export const orbStates = {
  speaking: { word: 'mluví', scale: 1.12, moves: true, tempo: calm },
  silent: { word: 'mlčí', scale: 1, moves: false, tempo: calm },
  listening: { word: 'poslouchá', scale: 0.92, moves: false, tempo: calm },
  /**
   * Nahrávání (návrh „Hlas · nahrávání“, #426): Bára poslouchá tvůj hlas, koule nad lištou
   * dýchá a točí se tempem z návrhu. Slovo je stejné jako u „poslouchá“, liší se jen pohyb.
   * U 1 Poslouchám (`hearing`) se točí za 3 s, pod prstem u 3 Drž a mluv (`holding`) za 2.5 s.
   * TODO(#282): návrh chce dýchání podle hlasitosti („v tichu se koule zpomalí“); tempo
   * podle `level` z nahrávání napojí #282.
   */
  hearing: { word: 'poslouchá', scale: 1, moves: true, tempo: motion.orbTempo.hearing },
  holding: { word: 'poslouchá', scale: 1, moves: true, tempo: motion.orbTempo.holding },
  /** Bára přemýšlí nad odpovědí (návrh 35, #705). */
  thinking: { word: THINKING_WORD, scale: 1, moves: true, tempo: motion.orbTempo.thinking },
  /** Hlavička, když Bára přemýšlí v rozhovoru pod ní (#705): slovo řekne stav, dýchá jen koule u přemýšlení. */
  thinkingBelow: { word: THINKING_WORD, scale: 1, moves: false, tempo: calm },
  awaitingConsent: { word: 'čeká na souhlas', scale: 1, moves: false, tempo: calm },
} as const satisfies Record<string, OrbStateLook>;

export type OrbState = keyof typeof orbStates;

export const orbStateNames = Object.keys(orbStates) as OrbState[];
