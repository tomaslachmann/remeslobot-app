import { baraColors, baraText } from './bara';
import { baseFill, baseLine, baseText, disabledColors } from './base';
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
} as const;
