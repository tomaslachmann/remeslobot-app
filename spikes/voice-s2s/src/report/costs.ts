// Útrata jednoho hovoru z deníku: GPT-Live po sekundách, gpt-realtime z usage odpovědí + přepis
// gpt-transcribe odhadem z délky zvuku, Haiku z tokenů backendu.
import type { Row } from '../../../voice-latency/src/report/load.ts';
import { settings } from '../config/settings.ts';

export type CallCost = { openAi: number; anthropic: number; note: string };

export function costOf(rows: readonly Row[]): CallCost {
  const sum = (type: string) => rows.filter((row) => row.type === type).reduce((total, row) => total + (row.cost_usd ?? 0), 0);
  const anthropic = sum('backend');
  const closed = rows.find((row) => row.type === 'openai_session_closed');
  const usage = rows.filter((row) => row.type === 'usage').at(-1);
  if (closed !== undefined || usage !== undefined) {
    const seconds = closed?.seconds ?? usage?.seconds ?? 0;
    return { openAi: (seconds / 60) * settings.live.usdPerMinute, anthropic, note: `GPT-Live ${seconds} s` };
  }
  const audioSeconds = rows.find((row) => row.type === 'socket_close')?.audio_seconds ?? 0;
  const transcription = (audioSeconds / 60) * settings.realtime.transcriptionUsdPerMinute;
  const responses = sum('response_done');
  return {
    openAi: responses + transcription,
    anthropic,
    note: `Realtime odpovědi ${responses.toFixed(4)} USD + přepis ~${transcription.toFixed(4)} USD`,
  };
}
