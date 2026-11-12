// Cena z `usageMetadata` Gemini (Live i REST): tokeny po modalitách × ceník z config/gemini.ts.
// Myšlenky (thoughtsTokenCount) se účtují jako textový výstup (pricing: „output price including thinking“).
// Live posílá usage po každé generaci a promptTokenCount je celý kontext (účtuje se znovu, cache v usage není);
// promptTokenCount bývá o ~8 % větší než součet promptTokensDetails, zbytek počítáme jako text (horní mez).
import type { LivePrice } from '../config/gemini.ts';

type ModalityCount = { modality?: string; tokenCount?: number };

const byModality = (details: ModalityCount[] | undefined, modality: string): number =>
  (details ?? []).filter((detail) => detail.modality === modality).reduce((total, detail) => total + (detail.tokenCount ?? 0), 0);

export type UsageTokens = { textIn: number; audioIn: number; textOut: number; audioOut: number };

export function usageTokens(usage: any): UsageTokens {
  return {
    textIn: Math.max(byModality(usage?.promptTokensDetails, 'TEXT'), (usage?.promptTokenCount ?? 0) - byModality(usage?.promptTokensDetails, 'AUDIO')),
    audioIn: byModality(usage?.promptTokensDetails, 'AUDIO'),
    textOut: byModality(usage?.responseTokensDetails, 'TEXT') + (usage?.thoughtsTokenCount ?? 0),
    audioOut: byModality(usage?.responseTokensDetails, 'AUDIO'),
  };
}

export function usageCostUsd(usage: any, price: LivePrice | undefined): number | null {
  if (usage === undefined || usage === null || price === undefined) return null;
  const tokens = usageTokens(usage);
  return (tokens.textIn * price.textIn + tokens.audioIn * price.audioIn + tokens.textOut * price.textOut + tokens.audioOut * price.audioOut) / 1e6;
}
