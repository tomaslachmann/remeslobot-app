// Útrata jednoho hovoru: OpenAI ze skutečného usage v logu provozu (openai-usage.ts); u starších hovorů
// bez logu z deníku (GPT-Live po sekundách, gpt-realtime z usage, přepis odhadem). Haiku z tokenů backendu.
import type { Row } from '../../../voice-latency/src/report/load.ts';
import { settings } from '../config/settings.ts';
import { openAiUsage } from './openai-usage.ts';

/** `azure`: syntéza hybridu (řádky `tts`: Azure podle znaků, Gemini TTS z usage). */
export type CallCost = { openAi: number; anthropic: number; azure: number; minutes: number; note: string };

const sumCost = (rows: readonly Row[]) => rows.reduce((total, row) => total + (row.cost_usd ?? 0), 0);

export function costOf(rows: readonly Row[], traffic: readonly Row[] = []): CallCost {
  const backend = rows.filter((row) => row.type === 'backend');
  const anthropic = sumCost(backend.filter((row) => (row.provider ?? 'anthropic') === 'anthropic'));
  const azure = sumCost(rows.filter((row) => row.type === 'tts'));
  const openAiBackend = sumCost(backend.filter((row) => row.provider === 'openai'));
  const audioSeconds = rows.find((row) => row.type === 'socket_close')?.audio_seconds ?? 0;
  const logged = openAiUsage(traffic);
  if (logged !== null) {
    const parts = Object.entries(logged.parts).map(([label, usd]) => `${label} ${usd.toFixed(5)}`).join(' + ');
    return { openAi: logged.usd, anthropic, azure, minutes: audioSeconds / 60, note: `z logu OpenAI: ${parts} USD` };
  }
  const closed = rows.find((row) => row.type === 'openai_session_closed');
  const usage = rows.filter((row) => row.type === 'usage').at(-1);
  if (closed !== undefined || usage !== undefined) {
    const seconds = closed?.seconds ?? usage?.seconds ?? 0;
    const live = (seconds / 60) * settings.live.usdPerMinute;
    return {
      openAi: live + openAiBackend,
      anthropic,
      azure,
      minutes: (audioSeconds || seconds) / 60,
      note: `GPT-Live ${seconds} s = ${live.toFixed(4)} USD, backend OpenAI ${openAiBackend.toFixed(5)} USD`,
    };
  }
  const transcription = (audioSeconds / 60) * settings.realtime.transcriptionUsdPerMinute;
  const responses = sumCost(rows.filter((row) => row.type === 'response_done'));
  return {
    openAi: responses + transcription + openAiBackend,
    anthropic,
    azure,
    minutes: audioSeconds / 60,
    note: `Realtime odpovědi ${responses.toFixed(4)} USD + přepis ~${transcription.toFixed(4)} USD`,
  };
}
