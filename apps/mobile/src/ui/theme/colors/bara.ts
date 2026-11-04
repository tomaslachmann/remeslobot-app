import { oklch, toHex } from './oklch';
import { fillColor, textColor } from './roles';

/**
 * Bára (návrh 8a): do 5 % plochy, jediné teplé a syté místo, jen tam, kde je Bára přítomná.
 * Žár nikdy na tlačítku ani na čísle (8a, 8b).
 */
export const baraColors = {
  /** Žár: koule, poslech, čára „teď“. */
  ember: fillColor('#ff7a50'),
} as const;

export const baraText = {
  /** Tmavý Žár: text „poslouchá“, „mluví“. */
  emberDark: textColor(toHex(oklch(0.55, 0.16, 40))),
} as const;
