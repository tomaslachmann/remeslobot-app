// Útrata hovoru: Gemini Live ze všech `gemini_usage` (každá generace účtuje celý kontext), Azure TTS a MAI
// z řádků s cost_usd (sdílené moduly s2s), minuty ze socket_close.
import type { Row } from '../../../voice-latency/src/report/load.ts';
import { gemini } from '../config/gemini.ts';
import { usageCostUsd } from '../gemini/usage.ts';

export type CallCost = { gemini: number; azure: number; minutes: number };

export function costOf(rows: readonly Row[]): CallCost {
  const geminiUsd = rows
    .filter((row) => row.type === 'gemini_usage')
    .reduce((total, row) => total + (usageCostUsd(row.usage, gemini.livePrices[row.model]) ?? 0), 0);
  const azure = rows.filter((row) => row.type === 'tts').reduce((total, row) => total + (row.cost_usd ?? 0), 0);
  const seconds = rows.find((row) => row.type === 'socket_close')?.audio_seconds ?? 0;
  return { gemini: geminiUsd, azure, minutes: seconds / 60 };
}
