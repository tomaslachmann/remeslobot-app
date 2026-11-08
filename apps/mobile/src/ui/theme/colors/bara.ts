import { emberColor } from './ember';

/**
 * Bára (návrh 8a): do 5 % plochy, jediné teplé a syté místo, jen tam, kde je Bára přítomná.
 * Žár nikdy na tlačítku ani na čísle (8a, 8b).
 */
export const baraColors = {
  /** Žár: koule, poslech, čára „teď“. */
  ember: emberColor('#ff7a50'),
  /**
   * Teplý lem záře, když Bára podá blok (návrh `brGlow`, vrchol `rgba(255,150,110,.45)`).
   * Vykreslí ho jen `emberPlaces.widgetArrival`.
   */
  arrivalLining: emberColor('#ff966e'),
} as const;

/**
 * Koule Báry (návrh „Identita“): kuželový přechod od Žáru přes žlutou, růžovou a fialovou
 * zpět k Žáru, rozmazaný, se světlem vlevo nahoře. Koule je vždy stejná, to je identita (8a).
 * Všechny barvy koule jsou `EmberColor`: patří jen kouli (`emberPlaces.orb`).
 */
export const orbColors = {
  /** Barvy přechodu po směru hodin od dvanácti; poslední navazuje zpět na první. */
  ring: [baraColors.ember, emberColor('#ffc15e'), emberColor('#f46fa0'), emberColor('#8a78ff')],
  /** Světlo na kouli: bílá s průhledností 0.9 ve středu, k okraji světla zmizí. */
  highlight: emberColor('#ffffff'),
  highlightOpacity: 0.9,
  /**
   * Kruh, který se při nahrávání šíří od koule (návrh „Hlas · nahrávání“, `brPulse`):
   * u Poslouchám okraj Žáru na 50 %, u Drž a mluv výplň Žáru na 25 %.
   */
  pulseLine: emberColor('#ff7a5080'),
  pulseFill: emberColor('#ff7a5040'),
  /** Halo přemýšlející koule (návrh 35, `bwHalo`): od středu teplá 55 %, růžová 25 %, u 72 % poloměru přechodu nic. */
  halo: [
    { color: emberColor('#ff8c6e'), opacity: 0.55, at: 0 },
    { color: emberColor('#f46fa0'), opacity: 0.25, at: 0.55 },
    { color: emberColor('#f46fa0'), opacity: 0, at: 0.72 },
  ],
} as const;

/**
 * Bára poslouchá (návrh „Hlas · nahrávání“): jediné místo v aplikaci, kde se barva hýbe.
 * Rámeček lišty je kuželový přechod koule (`orbColors.ring`); tady je vlnka, prosvícení spodku
 * a stín rámečku. Všechno jsou `EmberColor`, vydá je jen `emberPlaces.listening`.
 */
export const listeningColors = {
  /** Sloupky vlnky zleva doprava, pak znovu od začátku (`brWave`). */
  wave: ['#ff7a50', '#ffb347', '#ffc15e', '#f68f7d', '#f46fa0', '#c873d8', '#8a78ff'].map(emberColor),
  /** Prosvícení spodku obrazovky: `radial-gradient(120% 70% at 50% 100%, …)`. */
  glow: [
    { color: emberColor('#ffc15e47'), at: 0 },
    { color: emberColor('#f46fa024'), at: 0.45 },
    { color: emberColor('#ffffff00'), at: 0.75 },
  ],
  /** Stín pod rámečkem lišty: `0 10px 30px rgba(244,111,160,.25)`. */
  frameShadow: emberColor('#f46fa040'),
} as const;
