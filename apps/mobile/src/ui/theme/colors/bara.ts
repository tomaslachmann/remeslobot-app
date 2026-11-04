import { emberColor } from './ember';
import { oklch, toHex } from './oklch';
import { textColor } from './roles';

/**
 * Bára (návrh 8a): do 5 % plochy, jediné teplé a syté místo, jen tam, kde je Bára přítomná.
 * Žár nikdy na tlačítku ani na čísle (8a, 8b).
 */
export const baraColors = {
  /** Žár: koule, poslech, čára „teď“. */
  ember: emberColor('#ff7a50'),
} as const;

export const baraText = {
  /** Tmavý Žár: text „poslouchá“, „mluví“. */
  emberDark: textColor(toHex(oklch(0.55, 0.16, 40))),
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
} as const;
