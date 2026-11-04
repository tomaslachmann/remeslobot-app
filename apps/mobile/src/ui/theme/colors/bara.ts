import { oklch, toHex } from './oklch';

/**
 * Bára (návrh 8a): do 5 % plochy, jediné teplé a syté místo, jen tam, kde je Bára přítomná.
 * Žár nikdy na tlačítku ani na čísle (8a, 8b).
 */
export const baraColors = {
  /** Žár: koule, poslech, čára „teď“. */
  ember: '#ff7a50',
  /** Tmavý Žár: text „poslouchá“, „mluví“. */
  emberDark: toHex(oklch(0.55, 0.16, 40)),
} as const;
