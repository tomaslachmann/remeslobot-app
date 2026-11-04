import { auraSkies } from './aura';
import { baraColors, baraText, orbColors } from './bara';
import { baseFill, baseLine, baseText, disabledColors } from './base';
import { progressColors } from './progress';
import { lineColor } from './roles';
import { statusColors } from './status';

/**
 * Barvy po rolích z návrhu 8a. Text, výplně a okraje jsou oddělené skupiny i typy: text
 * komponenta bere jen z `colors.text` nebo z registru (popředí stavu, popisek tlačítka) a
 * každá barva textu má v `textPairs` ověřený kontrast. Barvy lidí dává `personColor`.
 */
export const colors = {
  text: { ...baseText, ...baraText },
  fill: baseFill,
  /** Okraje; `irreversible` je okraj pole s chybou v odstínu stavu Nevratné. */
  line: { ...baseLine, irreversible: lineColor(statusColors.irreversible.foreground) },
  disabled: disabledColors,
  bara: baraColors,
  status: statusColors,
  /** Koule Báry; Žár a barvy koule jen v kouli a jejích stavech (#424). */
  orb: orbColors,
  /** Aura za Bárou podle denní doby (8c). */
  aura: auraSkies,
  progress: progressColors,
} as const;
